# Copyright (c) 2026 Nadeshiko
# Licensed under the EUPL.
# SPDX-License-Identifier: EUPL-1.2
import hashlib
import math
import os
import struct
import sys
import tempfile
import time

from PIL import Image

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import adtmapper as am
Image.MAX_IMAGE_PIXELS=None
WORK=os.path.abspath(os.environ.get("WOW_MAP_WORK", os.path.join(tempfile.gettempdir(), "wow-map-work")))
ROOT=am.ROOT
FACTORS={"outland":1024/(am.TILE_WORLD*0.051446),"northrend":1024/(am.TILE_WORLD*0.050085),"az":1024/(am.TILE_WORLD*0.025140)}
def chunks(buf,start=0,end=None):
 pos=start
 end=end or len(buf)
 while pos+8<=end:
  fcc=buf[pos:pos+4][::-1].decode("ascii","replace")
  size=struct.unpack_from("<I",buf,pos+4)[0]
  yield fcc,pos+8,size
  pos+=8+size
def adt_placements(folder, fn, layer):
 data=open(os.path.join(ROOT,"World","Maps",folder,fn),"rb").read()
 top={f:(of,s) for f,of,s in chunks(data)}
 mwmo=data[top["MWMO"][0]:sum(top["MWMO"])] if "MWMO" in top else b""
 names=[x.decode().lower().replace("\\","/") for x in mwmo.split(b"\0") if x]
 out=[]
 if "MODF" in top:
  of,s=top["MODF"]
  for i in range(s//64):
   v=struct.unpack_from("<II6f6f4H",data,of+i*64)
   nid=v[0]
   if nid>=len(names): continue
   out.append((names[nid],v[2],v[3],v[4],v[5],v[6],v[7],v[8],v[9],v[10],v[11],v[12],v[13]))
 return out
def rot_matrix(rx,ry,rz):
 rx,ry,rz=math.radians(rx),math.radians(ry),math.radians(rz)
 cx,sx=math.cos(rx),math.sin(rx)
 cy,sy=math.cos(ry),math.sin(ry)
 cz,sz=math.cos(rz),math.sin(rz)
 Ry=[[cy,0,sy],[0,1,0],[-sy,0,cy]]
 Rx=[[1,0,0],[0,cx,-sx],[0,sx,cx]]
 Rz=[[cz,-sz,0],[sz,cz,0],[0,0,1]]
 def mm(A,B): return [[sum(A[i][k]*B[k][j] for k in range(3)) for j in range(3)] for i in range(3)]
 def mv(A,v): return [sum(A[i][k]*v[k] for k in range(3)) for i in range(3)]
 return mm(Ry,mm(Rx,Rz)),mv
def placement_transform(layer, factor, posx,posy,posz, rx,ry,rz,scale=1.0):
 R,mv=rot_matrix(rx,ry,rz)
 def world(local):
  q=(local[1]*scale,local[2]*scale,local[0]*scale)
  r=mv(R,q)
  ax=posx+r[0]
  ay=posy+r[1]
  az=posz+r[2]
  wx=am.ORIGIN-az
  wy=am.ORIGIN-ax
  sx,sy=am.stage_xy(layer,wx,wy)
  return (sx*factor, sy*factor, ay)
 p0=world((0,0,0))
 cols=[]
 for e in ((1,0,0),(0,1,0),(0,0,1)):
  p=world(e)
  cols.append(((p[0]-p0[0]),(p[1]-p0[1]),(p[2]-p0[2])))
 # px = p0[0] + ex0*lx + ey0*ly + ez0*lz etc
 c0=p0
 a=[[cols[0][0],cols[1][0],cols[2][0]],[cols[0][1],cols[1][1],cols[2][1]],[cols[0][2],cols[1][2],cols[2][2]]]
 return (c0,a)
def _iter_adt_files(folder):
 for n in os.listdir(os.path.join(ROOT,"World","Maps",folder)):
  if not n.lower().endswith(".adt"): continue
  parts=n[:-4].split("_")
  if len(parts)!=3: continue
  yield n,int(parts[1]),int(parts[2])

def _az_layer(folder,col,row):
 if folder=="Azeroth": return "az0"
 if folder=="Kalimdor": return "az1"
 if col>=40 and row<=22: return "az_eversong"
 if col>=49 and row>=31: return "az_azuremyst"
 return None

def list_jobs(mapid):
 jobs=[]
 if mapid=="az":
  for folder in ("Azeroth","Kalimdor","Expansion01"):
   for n,col,row in _iter_adt_files(folder):
    layer=_az_layer(folder,col,row)
    if layer is not None:
     jobs.append((folder,n,layer))
 else:
  folder={"outland":"Expansion01","northrend":"Northrend"}[mapid]
  for n,col,row in _iter_adt_files(folder):
   jobs.append((folder,n,mapid))
 return jobs
M2_CACHE={}
def m2_info(rel):
 if rel in M2_CACHE: return M2_CACHE[rel]
 try:
  d=open(os.path.join(ROOT,*rel.split("/")),"rb").read()
 except OSError:
  M2_CACHE[rel]=None
  return None
 if len(d)<184 or d[:4]!=b"MD20":
  M2_CACHE[rel]=None
  return None
 bb=struct.unpack_from("<6f",d,160)
 texs=[]
 tc,to=struct.unpack_from("<II",d,80)
 for i in range(tc):
  sl,so=struct.unpack_from("<II",d,to+i*16+8)
  if so<0 or sl<=0 or so+sl>len(d): continue
  t=d[so:so+sl].split(b"\0")[0].decode("utf-8","replace").lower().replace("\\","/")
  if t: texs.append(t)
 info=(bb,texs)
 M2_CACHE[rel]=info
 return info
def adt_m2_placements(folder, fn, layer, factor):
 data=open(os.path.join(ROOT,"World","Maps",folder,fn),"rb").read()
 top={f:(of,s) for f,of,s in chunks(data)}
 if "MMDX" not in top or "MDDF" not in top: return []
 mo,so=top["MMDX"]
 names=[x.decode("utf-8","replace").lower().replace("\\","/") for x in data[mo:mo+so].split(b"\0") if x]
 do,ds=top["MDDF"]
 out=[]
 for i in range(ds//36):
  v=struct.unpack_from("<II6f2H",data,do+i*36)
  nid=v[0]
  if nid>=len(names): continue
  root=names[nid]
  if not root.endswith(".m2"): continue
  if folder!="Expansion01": continue
  if not any(k in root for k in ("rock","cliff","overhang","spire","bridge","floatingrock","crystal")): continue
  if any(k in root for k in ("tree","bush","shrub","grass","seaweed","plant","flower","mushroom","pollen","critter","fish","bird","smoke","lightning","fire","splash","waterfall","fog","dust","cloud","canopy","thorn","fern","vine","dandelion")): continue
  info=m2_info(root)
  if not info: continue
  bb,texs=info
  scale=v[8]/1024.0
  ext=max(abs(bb[3]-bb[0]),abs(bb[4]-bb[1]),abs(bb[5]-bb[2]))*scale
  if ext<15.0: continue
  out.append((root,v[2],v[3],v[4],v[5],v[6],v[7],scale,bb,texs))
 return out
def build_map(mapid):
 factor=FACTORS[mapid]
 jobs=list_jobs(mapid)
 lines=[]
 roots=set()
 seen=set()
 m2count=0
 for folder,n,layer in jobs:
  for pl in adt_placements(folder,n,layer):
   root,px,py,pz,rx,ry,rz,minx,miny,minz,maxx,maxy,maxz=pl
   key=(root,round(px,2),round(py,2),round(pz,2),round(rx,2),round(ry,2),round(rz,2))
   if key in seen: continue
   seen.add(key)
   c0,a=placement_transform(layer,factor,px,py,pz,rx,ry,rz)
   # bbox via MODF extents in world axes: absX -> wy, absZ -> wx; wy uses ax extents [minx,maxx], wx uses az [minz,maxz]
   # stage sx linear in wy; sy linear in wx; evaluate corners with same transform using local? simpler compute stage from extents directly via order
   # stage_xy applied on two (wx,wy) corners; px = sx*factor
   # determine mapping from placement axes to world: wy = O-ax, wx=O-az
   p_a=am.stage_xy(layer, am.ORIGIN-minz, am.ORIGIN-minx)
   p_b=am.stage_xy(layer, am.ORIGIN-minz, am.ORIGIN-maxx)
   p_c=am.stage_xy(layer, am.ORIGIN-maxz, am.ORIGIN-minx)
   p_d=am.stage_xy(layer, am.ORIGIN-maxz, am.ORIGIN-maxx)
   xs=[p[0]*factor for p in (p_a,p_b,p_c,p_d)]
   ys=[p[1]*factor for p in (p_a,p_b,p_c,p_d)]
   pad=4.0
   xmin=min(xs)-pad
   xmax=max(xs)+pad
   ymin=min(ys)-pad
   ymax=max(ys)+pad
   roots.add(root)
   vals=[c0[0],c0[1],c0[2],a[0][0],a[0][1],a[0][2],a[1][0],a[1][1],a[1][2],a[2][0],a[2][1],a[2][2]]
   lines.append(root+"\t"+" ".join("%.6f"%v for v in vals)+"\t%.3f %.3f %.3f %.3f"%(xmin,xmax,ymin,ymax))
 os.makedirs(os.path.join(WORK,mapid),exist_ok=True)
 open(os.path.join(WORK,mapid,"placements.tsv"),"w",encoding="utf-8").write("\n".join(lines)+"\n")
 print(mapid,"placements",len(lines),"roots",len(roots),"m2",m2count,"factor",factor,"W",round(966*factor),"H",round(732*factor),flush=True)
 return roots
if __name__=="__main__":
 mode=sys.argv[1]
 if mode=="placements":
  for m in ("outland","northrend","az"): build_map(m)
 elif mode=="textures":
  # collect materials from all roots used in all maps
  roots=set()
  for m in ("outland","northrend","az"):
   for ln in open(os.path.join(WORK,m,"placements.tsv"),encoding="utf-8"):
    roots.add(ln.split("\t")[0])
  texs=set()
  for r in roots:
   if r.endswith(".m2"):
    info=m2_info(r)
    if info: texs.update(info[1])
    continue
   p=os.path.join(ROOT,*r.split("/"))
   d=open(p,"rb").read()
   top={f:(of,s) for f,of,s in chunks(d)}
   motx=d[top["MOTX"][0]:sum(top["MOTX"])] if "MOTX" in top else b""
   if "MOMT" in top:
    of,s=top["MOMT"]
    for i in range(s//64):
     to=struct.unpack_from("<I",d,of+i*64+12)[0]
     t=motx[to:].split(b"\0")[0].decode("utf-8","replace")
     if t: texs.add(t.lower().replace("\\","/"))
  print("textures",len(texs),flush=True)
  idx=[]
  miss=[]
  t0=time.time()
  for i,t in enumerate(sorted(texs)):
   p=am.resolve_texture(t)
   if not p:
       miss.append(t)
       continue
   h=hashlib.md5(t.encode(),usedforsecurity=False).hexdigest()
   outp=os.path.join(WORK,"tex",h+".rgba")
   if not os.path.exists(outp):
    im=Image.open(p).convert("RGBA")
    if max(im.size)>256:
     im=im.resize((256,256),Image.LANCZOS)
    w,h2=im.size
    open(outp,"wb").write(im.tobytes())
    open(outp+".dim","w").write(f"{w} {h2}")
   else:
    w,h2=map(int,open(outp+".dim").read().split())
   idx.append(f"{t}\t{outp}\t{w}\t{h2}")
   if (i+1)%500==0: print("tex",i+1,"elapsed",round(time.time()-t0,1),flush=True)
  open(os.path.join(WORK,"textures.tsv"),"w",encoding="utf-8").write("\n".join(idx)+"\n")
  print("done textures",len(idx),"missing",len(miss),"time",round(time.time()-t0,1),flush=True)
