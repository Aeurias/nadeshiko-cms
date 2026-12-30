# Copyright (c) 2026 Nadeshiko
# Licensed under the EUPL.
# SPDX-License-Identifier: EUPL-1.2
import concurrent.futures as cf
import gc
import math
import os
import shutil
import subprocess
import sys
import time

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import numpy as np
from PIL import Image, ImageFilter
import adtmapper as am
import wmo_prep as wp
Image.MAX_IMAGE_PIXELS=None
WORK=wp.WORK
TILE=512
OCEAN_SS=2
OCEAN_STOPS=[(0.0,(20,38,58)),(2.0,(19,36,56)),(5.0,(17,33,52)),(10.0,(15,29,47)),(18.0,(13,25,41)),(28.0,(10,20,35)),(40.0,(8,16,28)),(55.0,(7,14,24)),(70.0,(7,13,23))]
OCEAN_DS=np.array([q[0] for q in OCEAN_STOPS],dtype=np.float32)
OCEAN_CS=np.array([q[1] for q in OCEAN_STOPS],dtype=np.float32)
TEXTURE_STYLE='ripples'
TEXTURE_SCALE=0.4
FADE_DISTANCE=50.0
FADE_EXPONENT=2.0
TEXTURE_STRENGTH=0.2
TINT_STRENGTH=15.0
WARP_STRENGTH=7.0
BASE_BRIGHTNESS=0.9
FOAM_STRENGTH=0.1
FOAM_DISTANCE=5.0
FOAM_SPACING=1.0
FOAM_WARP=8.0
FOAM_SHARPNESS=5.0
EDGE_FEATHER=0.8
def _vnoise(x,y,seed):
    ix=np.floor(x); iy=np.floor(y); fx=x-ix; fy=y-iy
    u=fx*fx*(3-2*fx); v=fy*fy*(3-2*fy)
    def h(a,b):
        r=np.sin(a*127.1+b*311.7+seed*74.7)*43758.5453
        return r-np.floor(r)
    return (h(ix,iy)*(1-u)+h(ix+1,iy)*u)*(1-v)+(h(ix,iy+1)*(1-u)+h(ix+1,iy+1)*u)*v
def build_ocean_noise(n1_path,n2_path):
    Wn=966*OCEAN_SS; Hn=732*OCEAN_SS
    yy,xx=np.mgrid[0:Hn,0:Wn].astype(np.float32)
    sx=(xx+0.5)/OCEAN_SS; sy=(yy+0.5)/OCEAN_SS
    if not os.path.exists(n1_path):
        n=np.zeros((Hn,Wn),dtype=np.float32)
        for sc,amp,seed in [(18.0,0.34,1),(8.0,0.26,2),(3.5,0.18,3),(1.5,0.12,4),(0.7,0.08,5)]:
            n+=amp*(_vnoise(sx/sc,sy/sc,seed)-0.5)*2.0
        np.save(n1_path,np.clip(n,-1.0,1.0).astype(np.float32))
    tex=np.zeros((Hn,Wn),dtype=np.float32)
    for sc,amp,seed in [(10.0,0.42,21),(4.5,0.28,22),(2.0,0.18,23),(0.9,0.12,24)]:
        eff=sc*TEXTURE_SCALE
        t=1.0-np.abs(_vnoise(sx/eff+3.7,sy/eff-1.3,seed)*2.0-1.0)
        tex+=amp*(t-0.5)*2.0
    tex/=0.75
    np.save(n2_path,np.clip(tex,-1.0,1.0).astype(np.float32))

def patch_bbox(job,factor,W,H):
    layer,f,row,col,path=job
    X_hi=am.ORIGIN-row*am.TILE_WORLD; X_lo=am.ORIGIN-(row+1)*am.TILE_WORLD
    Y_hi=am.ORIGIN-col*am.TILE_WORLD; Y_lo=am.ORIGIN-(col+1)*am.TILE_WORLD
    sx0,sy0=am.stage_xy(layer,X_hi,Y_hi); sx1,sy1=am.stage_xy(layer,X_lo,Y_lo)
    ax0=min(sx0,sx1); ax1=max(sx0,sx1); ay0=min(sy0,sy1); ay1=max(sy0,sy1)
    x0=max(0,round(ax0*factor)); x1=min(W,round(ax1*factor)); y0=max(0,round(ay0*factor)); y1=min(H,round(ay1*factor))
    return x0,y0,x1,y1

def ordered_jobs(mapid):
    jobs=wp.list_jobs(mapid)
    factor=wp.FACTORS[mapid]
    def key(j):
        folder,nm,layer=j
        overlay=1 if (mapid=="az" and layer in ("az_eversong","az_azuremyst")) else 0
        return (overlay,folder,nm,layer)
    jobs.sort(key=key)
    out=[]
    for folder,nm,layer in jobs:
        parts=nm[:-4].split("_")
        col,row=int(parts[1]),int(parts[2])
        out.append((layer,factor,row,col,os.path.join(am.ROOT,"World","Maps",folder,nm)))
    return out

_REF_CACHE={}
def map_layer_id(layer):
    return "az" if layer.startswith("az") else layer

def reference_crop(mapid,factor,x0,y0,w,h):
    if mapid not in _REF_CACHE:
        fname={"az":"azeroth-hd.webp","northrend":"northrend.jpg","outland":"outland.jpg"}[mapid]
        _REF_CACHE[mapid]=Image.open(os.path.join(os.environ.get("WOW_MAP_REFERENCE_DIR", os.path.join(os.getcwd(), "public", "assets", "img", "maps")),fname)).convert("RGB")
    ref=_REF_CACHE[mapid]
    sx=ref.size[0]/966.0; sy=ref.size[1]/732.0
    box=(x0/factor*sx,y0/factor*sy,(x0+w)/factor*sx,(y0+h)/factor*sy)
    return np.asarray(ref.resize((w,h),Image.Resampling.BICUBIC,box=box),dtype=np.float32)

MINIMAP_ROOT=os.path.join(os.path.dirname(os.path.abspath(__file__)),"minimap")
_MINIMAP_CACHE={}
def minimap_tile(path,w,h):
    folder=os.path.basename(os.path.dirname(path))
    nm=os.path.basename(path)
    parts=nm[:-4].split("_")
    key=(folder,parts[1],parts[2])
    if key not in _MINIMAP_CACHE:
        fp=os.path.join(MINIMAP_ROOT,folder,f"map{parts[1]}_{parts[2]}.blp")
        _MINIMAP_CACHE[key]=Image.open(fp).convert("RGB") if os.path.exists(fp) else None
    tile=_MINIMAP_CACHE[key]
    if tile is None: return None
    return np.asarray(tile.resize((w,h),Image.Resampling.BICUBIC),dtype=np.float32)

def fill_placeholder_art(arr,flat,mapid,factor,x0,y0,path=None,land=None):
    return arr

def render_patch_to_disk(task):
    seq,job,patchdir=task
    layer,f,row,col,path=job
    res=am._render_one((layer,f,row,col,path), return_height=True, return_flat=True)
    if res is None: return None
    y0,x0,h,w,raw,land,height,flatraw=res
    arr=np.frombuffer(raw,dtype=np.uint8).reshape(h,w,3).copy()
    flat=np.frombuffer(flatraw,dtype=np.uint8).reshape(h,w).astype(bool)
    landmask=np.frombuffer(land,dtype=np.uint8).reshape(h,w).astype(bool) if land is not None else None
    arr=fill_placeholder_art(arr,flat,map_layer_id(layer),f,x0,y0,path,landmask)
    raw=arr.tobytes()
    base=os.path.join(patchdir,str(seq))
    with open(base+".rgb","wb") as fh: fh.write(raw)
    hasmask=land is not None
    if hasmask:
        with open(base+".land","wb") as fh: fh.write(landmask.astype(np.uint8).tobytes())
    with open(base+".hgt","wb") as fh: fh.write(height)
    return (seq,y0,x0,h,w,hasmask)

def low_land_mask(job):
    layer,f,row,col,path=job
    res=am._render_one((layer,f,row,col,path))
    if res is None or len(res)!=6: return None
    return (res[0],res[1],res[2],res[3],res[5])

def build_low_dist(mapid,factor,workers):
    out=os.path.join(WORK,f"{mapid}-halo")
    dist_path=os.path.join(out,"dist_low.npy")
    meta_path=os.path.join(out,"meta.txt")
    n1_path=os.path.join(out,"ocean_n1.npy")
    n2_path=os.path.join(out,"ocean_n2.npy")
    if os.path.exists(dist_path) and os.path.exists(meta_path):
        print("halo dist exists",flush=True)
        build_ocean_noise(n1_path,n2_path)
        return dist_path,meta_path,n1_path,n2_path
    os.makedirs(out,exist_ok=True)
    factor_low=factor/8.0
    Wl=round(966*factor_low); Hl=round(732*factor_low)
    jobs=[(layer,factor_low,row,col,path) for layer,f,row,col,path in ordered_jobs(mapid)]
    land=np.zeros((Hl,Wl),dtype=np.uint8)
    t0=time.time(); n=0
    with cf.ProcessPoolExecutor(max_workers=workers) as pool:
        for res in pool.map(low_land_mask,jobs,chunksize=8):
            if res is None: continue
            y0,x0,h,w,raw=res
            m=np.frombuffer(raw,dtype=np.uint8).reshape(h,w).astype(bool)
            land[y0:y0+h,x0:x0+w][m]=1
            n+=1
            if n%500==0: print("low",n,"elapsed",round(time.time()-t0,1),flush=True)
    print("low land rendered",n,"jobs",len(jobs),"size",Wl,Hl,"time",round(time.time()-t0,1),flush=True)
    from scipy.ndimage import distance_transform_edt
    t1=time.time()
    dist=distance_transform_edt(land==0).astype(np.float32)
    print("edt done",round(time.time()-t1,1),flush=True)
    np.save(dist_path,dist)
    open(meta_path,"w").write(f"{factor_low} {Wl} {Hl}\n")
    build_ocean_noise(n1_path,n2_path)
    return dist_path,meta_path,n1_path,n2_path

def halo_worker(task):
    tx,ty,x0,y0,x1,y1,factor_low,factor,dist_path,n1_path,n2_path,outpath=task
    w=x1-x0; h=y1-y0
    dist_low=np.load(dist_path,mmap_mode="r")
    n1_arr=np.load(n1_path,mmap_mode="r")
    n2_arr=np.load(n2_path,mmap_mode="r")
    gy,gx=np.mgrid[y0:y1,x0:x1]
    lx=(gx+0.5)*(factor_low/factor)-0.5
    ly=(gy+0.5)*(factor_low/factor)-0.5
    from scipy.ndimage import map_coordinates
    dpx=map_coordinates(dist_low,[ly,lx],order=1,mode="nearest")
    q=dpx/factor_low
    nx=(gx+0.5)/factor*OCEAN_SS-0.5
    ny=(gy+0.5)/factor*OCEAN_SS-0.5
    n1=map_coordinates(n1_arr,[ny,nx],order=1,mode="nearest")
    n2=map_coordinates(n2_arr,[ny,nx],order=1,mode="nearest")
    q2=np.maximum(q+n1*WARP_STRENGTH*np.clip(q/10.0,0.0,1.0),0.0)
    col=np.stack([np.interp(q2,OCEAN_DS,OCEAN_CS[:,i]) for i in range(3)],axis=-1).astype(np.float32)*BASE_BRIGHTNESS
    tex_fade=np.clip(1.0-q2/FADE_DISTANCE,0.0,1.0)**FADE_EXPONENT
    t=n2
    col*=1.0+t[...,None]*TEXTURE_STRENGTH*tex_fade[...,None]
    col+=(np.maximum(t,0.0)*tex_fade)[...,None]*(TINT_STRENGTH*np.array([14.0/34.0,24.0/34.0,1.0],dtype=np.float32))
    surf=np.clip(1.0-q2/FOAM_DISTANCE,0.0,1.0)
    if FOAM_STRENGTH>0.0:
        phase=q2*(2.0*np.pi/FOAM_SPACING)+t*FOAM_WARP+np.sin(q2*0.7+t*2.0)*0.45
        crest=np.power(np.maximum(np.sin(phase),0.0),FOAM_SHARPNESS)
        wash=np.maximum(1.0-q2/1.1,0.0)
        foam=np.minimum(1.0,(crest*0.9+wash*0.5)*(surf**1.25)*FOAM_STRENGTH)[...,None]
        col=col*(1.0-foam)+np.array([225.0,240.0,246.0],dtype=np.float32)*foam
    halo=col
    col=np.clip(halo+0.5,0,255).astype(np.uint8)
    # load terrain tile and apply where land mask false; mask stored separately
    rgb=np.fromfile(outpath+".terrain",dtype=np.uint8).reshape(TILE,TILE,3)
    land=np.fromfile(outpath+".land",dtype=np.uint8).reshape(TILE,TILE)[:h,:w]
    dst=rgb[:h,:w]
    water=land==0
    from scipy.ndimage import gaussian_filter
    alpha=gaussian_filter(water.astype(np.float32),sigma=EDGE_FEATHER)
    alpha=np.where(water,np.maximum(alpha,0.5),np.minimum(alpha,0.5))
    dst[:]=np.clip(dst.astype(np.float32)*(1.0-alpha[...,None])+col.astype(np.float32)*alpha[...,None]+0.5,0,255).astype(np.uint8)
    rgb.tofile(outpath+".rgb")

def run_cmd(cmd):
    print("CMD"," ".join(cmd),flush=True)
    r=subprocess.run(cmd,capture_output=True,text=True)
    if r.returncode!=0:
        print(r.stdout); print(r.stderr); raise SystemExit("cmd failed")
    tail=r.stderr.strip().splitlines()[-8:]
    print("\n".join(tail),flush=True)

def gen_map(mapid,outdir,workers=12,band_rows=8,only_bands=None,target_maxlevel=None):
    factor=wp.FACTORS[mapid]; Wt=round(966*factor); Ht=round(732*factor)
    natural=math.ceil(math.log2(max(Wt,Ht)))
    maxlevel=natural
    if target_maxlevel is not None and target_maxlevel<natural:
        factor*=2.0**(target_maxlevel-natural)
        wp.FACTORS[mapid]=factor
        maxlevel=target_maxlevel
    wp.build_map(mapid)
    W=round(966*factor); H=round(732*factor)
    cols=(W+TILE-1)//TILE; rows=(H+TILE-1)//TILE
    print("MAP",mapid,"size",W,H,"factor",factor,"tiles",cols,rows,"maxlevel",maxlevel,flush=True)
    os.makedirs(outdir,exist_ok=True)
    level_dir=os.path.join(outdir,str(maxlevel)); os.makedirs(level_dir,exist_ok=True)
    jobs=ordered_jobs(mapid)
    # precompute patch bounds
    pboxes=[]
    for i,job in enumerate(jobs):
        b=patch_bbox(job,factor,W,H)
        if b[2]<=b[0] or b[3]<=b[1]: continue
        pboxes.append((i,job,b))
    print("jobs",len(jobs),"active",len(pboxes),flush=True)
    dist_path=None; meta=None; factor_low=None; n1_path=None; n2_path=None
    if mapid in ("az","northrend"):
        dist_path,meta,n1_path,n2_path=build_low_dist(mapid,factor,workers)
        factor_low,Wl,Hl=map(lambda x: float(x),open(meta).read().split())
    # placements lines for band filtering
    pl_lines=open(os.path.join(WORK,mapid,"placements.tsv"),encoding="utf-8").read().splitlines()
    hidden_roots=()
    pl_parsed=[]
    for ln in pl_lines:
        p=ln.split("\t"); bb=list(map(float,p[2].split()))
        if p[0].startswith(hidden_roots): continue
        pl_parsed.append((p[0]+"\t"+p[1]+"\t"+p[2],bb))

    band_list=[]
    for ty0 in range(0,rows,band_rows):
        ty1=min(rows-1,ty0+band_rows-1)
        if only_bands is not None and not (ty0//band_rows in only_bands): continue
        band_list.append((ty0,ty1))
    for ty0,ty1 in band_list:
        band_y0=ty0*TILE; band_y1=min(H,(ty1+1)*TILE); bandH=band_y1-band_y0
        # resume skip if all target tiles exist for this band
        done_all=True
        for ty in range(ty0,ty1+1):
            for tx in range(cols):
                if not os.path.exists(os.path.join(level_dir,f"{tx}_{ty}.webp")): done_all=False; break
            if not done_all: break
        if done_all:
            print(f"band rows {ty0}-{ty1} already complete, skipping",flush=True); continue
        tband=time.time()
        band_jobs=[]
        for seq,job,b in pboxes:
            x0,y0,x1,y1=b
            if y1<=band_y0 or y0>=band_y1: continue
            band_jobs.append((seq,job))
        patchdir=os.path.join(WORK,mapid,f"patches_{ty0}_{ty1}")
        if os.path.isdir(patchdir): shutil.rmtree(patchdir)
        os.makedirs(patchdir)
        t0=time.time(); results=[]
        with cf.ProcessPoolExecutor(max_workers=workers) as pool:
            futs=[pool.submit(render_patch_to_disk,(seq,job,patchdir)) for seq,job in band_jobs]
            for fut in cf.as_completed(futs):
                r=fut.result()
                if r is not None: results.append(r)
        print(f"band {ty0}-{ty1}: rendered {len(results)}/{len(band_jobs)} patches in {time.time()-t0:.1f}s",flush=True)
        results.sort(key=lambda r:r[0])
        canvas=np.zeros((bandH,W,3),dtype=np.uint8)
        land=np.zeros((bandH,W),dtype=np.uint8) if mapid in ("az","northrend") else None
        cheight=np.full((bandH,W),-10000.0,dtype=np.float32)
        for seq,y0,x0,h,w,hasmask in results:
            base=os.path.join(patchdir,str(seq))
            raw=open(base+".rgb","rb").read()
            arr=np.frombuffer(raw,dtype=np.uint8).reshape(h,w,3)
            hgt=np.frombuffer(open(base+".hgt","rb").read(),dtype="<f4").reshape(h,w)
            ya=max(y0,band_y0); yb=min(y0+h,band_y1)
            if yb<=ya:
                os.remove(base+".rgb"); os.remove(base+".hgt")
                if hasmask: os.remove(base+".land")
                continue
            sy0=ya-y0; sy1=yb-y0
            dst=canvas[ya-band_y0:yb-band_y0,x0:x0+w]
            hdst=cheight[ya-band_y0:yb-band_y0,x0:x0+w]
            if hasmask:
                m=np.frombuffer(open(base+".land","rb").read(),dtype=np.uint8).reshape(h,w).astype(bool)
                ms=m[sy0:sy1]
                dst[ms]=arr[sy0:sy1][ms]
                land[ya-band_y0:yb-band_y0,x0:x0+w][ms]=1
                hdst[ms]=hgt[sy0:sy1][ms]
            else:
                dst[:]=arr[sy0:sy1]
                hdst[:]=hgt[sy0:sy1]
            os.remove(base+".rgb"); os.remove(base+".hgt")
            if hasmask: os.remove(base+".land")
        shutil.rmtree(patchdir,ignore_errors=True)
        terrain_dir=os.path.join(WORK,mapid,f"terrain_{ty0}_{ty1}")
        if os.path.isdir(terrain_dir): shutil.rmtree(terrain_dir)
        os.makedirs(terrain_dir)
        t1=time.time()
        # Build terrain tiles and optional halo
        halo_tasks=[]
        for ty in range(ty0,ty1+1):
            for tx in range(cols):
                x0=tx*TILE; x1=min(W,x0+TILE); y0=ty*TILE; y1=min(H,y0+TILE)
                sub=canvas[y0-band_y0:y1-band_y0,x0:x1]
                tile=np.zeros((TILE,TILE,3),dtype=np.uint8)
                tile[:y1-y0,:x1-x0]=sub
                op=os.path.join(terrain_dir,f"{tx}_{ty}.rgb")
                htile=np.full((TILE,TILE),-10000.0,dtype=np.float32)
                htile[:y1-y0,:x1-x0]=cheight[y0-band_y0:y1-band_y0,x0:x1]
                htile.astype("<f4").tofile(os.path.join(terrain_dir,f"{tx}_{ty}.hgt"))
                if mapid in ("az","northrend"):
                    landtile=np.zeros((TILE,TILE),dtype=np.uint8)
                    landtile[:y1-y0,:x1-x0]=land[y0-band_y0:y1-band_y0,x0:x1]
                    # store full 512 terrain temp and land temp for halo worker
                    tmp=os.path.join(terrain_dir,f"{tx}_{ty}")
                    tile.tofile(tmp+".terrain")
                    landtile.tofile(tmp+".land")
                    halo_tasks.append((tx,ty,x0,y0,x1,y1,factor_low,factor,dist_path,n1_path,n2_path,tmp))
                    # full padded tile padded to 512 will be produced by halo worker using tmp.rgb base? create base file
                    tile.tofile(op)
                    # Need halo worker to use tmp.terrain and tmp.land write tmp.rgb; then rename to op
                    os.remove(op)
                else:
                    tile.tofile(op)
        if mapid in ("az","northrend"):
            with cf.ProcessPoolExecutor(max_workers=max(1,min(workers,8))) as pool:
                list(pool.map(halo_worker,halo_tasks,chunksize=16))
            for tx,ty,x0,y0,x1,y1,factor_low,factor,dist_path,n1_path,n2_path,tmp in halo_tasks:
                os.replace(tmp+".rgb",os.path.join(terrain_dir,f"{tx}_{ty}.rgb"))
                os.remove(tmp+".terrain"); os.remove(tmp+".land")
        print(f"band {ty0}-{ty1}: terrain tiles written in {time.time()-t1:.1f}s",flush=True)
        del canvas, land, cheight; gc.collect()
        # Filter placements for band and run WMO renderer
        wmo_out=os.path.join(WORK,mapid,f"wmo_{ty0}_{ty1}")
        if os.path.isdir(wmo_out): shutil.rmtree(wmo_out)
        os.makedirs(wmo_out)
        pl_band=os.path.join(WORK,mapid,f"pl_{ty0}_{ty1}.tsv")
        with open(pl_band,"w",encoding="utf-8") as fh:
            for line,bb in pl_parsed:
                if bb[3]<band_y0-8 or bb[2]>band_y1+8: continue
                fh.write(line+"\n")
        exe=os.environ.get("WMO_RENDER_EXE", os.path.join(os.path.dirname(os.path.abspath(__file__)),"cs","bin","Release","net8.0","wmo_render.exe"))
        wowroot=am.ROOT
        t2=time.time()
        if not os.environ.get("NOWMO"):
            run_cmd([exe,wowroot,os.path.join(WORK,"textures.tsv"),pl_band,terrain_dir,wmo_out,str(cols),str(rows),str(workers),str(ty0),str(ty1)])
        print(f"band {ty0}-{ty1}: wmo render {time.time()-t2:.1f}s",flush=True)
        # Encode level max tiles
        t3=time.time(); enc_tasks=[]
        for ty in range(ty0,ty1+1):
            for tx in range(cols):
                tw=min(TILE,W-tx*TILE); th=min(TILE,H-ty*TILE)
                wpth=os.path.join(wmo_out,f"{tx}_{ty}.rgb")
                src=wpth if os.path.exists(wpth) else os.path.join(terrain_dir,f"{tx}_{ty}.rgb")
                dstp=os.path.join(level_dir,f"{tx}_{ty}.webp")
                enc_tasks.append((src,dstp,tw,th))
        with cf.ProcessPoolExecutor(max_workers=workers) as pool:
            for i,_ in enumerate(pool.map(encode_level_tile,enc_tasks,chunksize=8)):
                pass
        print(f"band {ty0}-{ty1}: encoded {len(enc_tasks)} tiles in {time.time()-t3:.1f}s total {time.time()-tband:.1f}s",flush=True)
        shutil.rmtree(terrain_dir,ignore_errors=True); shutil.rmtree(wmo_out,ignore_errors=True)
        try: os.remove(pl_band)
        except OSError: pass
    # Build mips if all level max tiles exist
    missing=0
    for ty in range(rows):
        for tx in range(cols):
            if not os.path.exists(os.path.join(level_dir,f"{tx}_{ty}.webp")): missing+=1
    if missing:
        print("max level missing tiles",missing,"skipping mips (resume needed)",flush=True); return
    build_mips(outdir,W,H,maxlevel,workers,level_dir)

def encode_level_tile(task):
    src,dstp,tw,th=task
    arr=np.fromfile(src,dtype=np.uint8).reshape(TILE,TILE,3)
    im=Image.fromarray(arr[:th,:tw])
    tmp=dstp+".tmp"
    im.save(tmp,"WEBP",quality=80,method=4)
    os.replace(tmp,dstp)
    return 1

def mip_tile_task(task):
    base_dir,W,H,maxlevel,level,dx,dy=task
    lw=(W+(1<<(maxlevel-level))-1)>>(maxlevel-level)
    lh=(H+(1<<(maxlevel-level))-1)>>(maxlevel-level)
    sw=(W+(1<<(maxlevel-(level+1)))-1)>>(maxlevel-(level+1))
    sh=(H+(1<<(maxlevel-(level+1)))-1)>>(maxlevel-(level+1))
    src_x0=dx*2*TILE; src_x1=min(sw,src_x0+2*TILE)
    src_y0=dy*2*TILE; src_y1=min(sh,src_y0+2*TILE)
    dst_w=min(TILE,lw-dx*TILE); dst_h=min(TILE,lh-dy*TILE)
    canvas=Image.new("RGB",(src_x1-src_x0,src_y1-src_y0))
    srcdir=os.path.join(base_dir,str(level+1))
    for sy in range(src_y0//TILE,(src_y1-1)//TILE+1):
        for sx in range(src_x0//TILE,(src_x1-1)//TILE+1):
            im=Image.open(os.path.join(srcdir,f"{sx}_{sy}.webp")).convert("RGB")
            canvas.paste(im,(sx*TILE-src_x0,sy*TILE-src_y0))
    if canvas.size!=(dst_w,dst_h):
        canvas=canvas.resize((dst_w,dst_h),Image.LANCZOS)
    outdir=os.path.join(base_dir,str(level)); dstp=os.path.join(outdir,f"{dx}_{dy}.webp")
    tmp=dstp+".tmp"; canvas.save(tmp,"WEBP",quality=92,method=4); os.replace(tmp,dstp)
    return 1

def build_mips(base_dir,W,H,maxlevel,workers,level_dir=None):
    print("building mips from level",maxlevel,flush=True)
    t0=time.time()
    for level in range(maxlevel-1,-1,-1):
        lw=(W+(1<<(maxlevel-level))-1)>>(maxlevel-level)
        lh=(H+(1<<(maxlevel-level))-1)>>(maxlevel-level)
        cols=(lw+TILE-1)//TILE; rows=(lh+TILE-1)//TILE
        ld=os.path.join(base_dir,str(level)); os.makedirs(ld,exist_ok=True)
        tasks=[(base_dir,W,H,maxlevel,level,dx,dy) for dy in range(rows) for dx in range(cols)]
        with cf.ProcessPoolExecutor(max_workers=workers) as pool:
            list(pool.map(mip_tile_task,tasks,chunksize=8))
        print(f"  level {level}: {cols}x{rows}={len(tasks)} tiles elapsed {time.time()-t0:.1f}s",flush=True)

if __name__=="__main__":
    mapid=sys.argv[1]; outdir=sys.argv[2]
    workers=int(sys.argv[3]) if len(sys.argv)>3 else 12
    band_rows=int(sys.argv[4]) if len(sys.argv)>4 else 8
    only=None
    if len(sys.argv)>5:
        raw=sys.argv[5].strip()
        only=set(int(x) for x in raw.split(",") if x!="") if raw else None
    target_maxlevel=int(sys.argv[6]) if len(sys.argv)>6 else None
    gen_map(mapid,outdir,workers,band_rows,only,target_maxlevel)
