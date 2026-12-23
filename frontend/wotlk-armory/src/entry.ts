/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Armory 3D character viewer boot, bundled from @roboto_/wotlk-viewer-core.
 *
 * The page hands this script a container (#model) carrying
 * data-base (the model data server URL) and data-appearance (the
 * character's race, gender, skin, hair and equipped items as JSON).
 */
import { Box3, Object3D, Vector3 } from "three";
import {
	AssetManager,
	BACKDROP_CHARACTER_ATTACHMENT,
	BackdropBuilder,
	CharacterBuilder,
	GameData,
	HttpDataSource,
	mountInstance,
	Viewer,
	type CharacterAppearance,
} from "@roboto_/wotlk-viewer-core";

const container = document.getElementById("model");
window.addEventListener("unhandledrejection", (event) => console.error("armory rejection", event.reason));

const CHAR_TARGET_HEIGHT = 1.35;

if (container) {
	const showModelError = (message: string): void => {
		if (container.querySelector(".cms-armory__model-error")) return;
		const note = document.createElement("p");
		note.className = "cms-armory__model-error";
		note.textContent = message;
		container.append(note);
	};
	let payload: CharacterAppearance;
	try {
		payload = JSON.parse(container.dataset.appearance ?? "{}") as CharacterAppearance;
	} catch {
		showModelError("The character preview could not be read.");
		throw new Error("armory: invalid appearance payload");
	}
	const base = container.dataset.base ?? "";
	const assets = new AssetManager(new HttpDataSource(`${base}/data`));
	let viewer: Viewer;
	try {
		viewer = new Viewer({ container, background: null });
	} catch {
		showModelError("The 3D preview needs WebGL, which this browser does not provide. The equipment list still shows everything the character wears.");
		throw new Error("armory: WebGL unavailable");
	}
	viewer.start();
	// The tab navigation re-runs this bundle after each swap; exposing
	// the teardown lets it stop the loop and free the WebGL context.
	(window as Window & { __armoryViewerDispose?: () => void }).__armoryViewerDispose = () => {
		viewer.dispose();
	};
	(window as Window & { __armoryViewerPause?: () => void; __armoryViewerResume?: () => void }).__armoryViewerPause = () => {
		viewer.stop();
	};
	(window as Window & { __armoryViewerResume?: () => void }).__armoryViewerResume = () => {
		viewer.start();
	};
	let sceneFov = 0;
	let homeQuat = viewer.backdropCamera.quaternion.clone();
	const applyFraming = (): void => {
		if (!sceneFov) return;
		const view = viewer as unknown as { backdropFov: number };
		view.backdropFov = sceneFov * 0.55;
		const camera = viewer.backdropCamera;
		// World-space aim: yaw about the world up axis, then pitch about
		// the camera's own right axis; chaining local rotations tilted the view.
		const up = new Vector3(0, 1, 0);
		const direction = new Vector3(0, 0, -1).applyQuaternion(homeQuat).applyAxisAngle(up, -0.02);
		const right = new Vector3(1, 0, 0).applyQuaternion(homeQuat).applyAxisAngle(up, -0.02);
		direction.applyAxisAngle(right, -0.12);
		camera.lookAt(camera.position.clone().add(direction));
		viewer.resize();
	};
	window.addEventListener("resize", () => {
		viewer.resize();
		applyFraming();
	});

	const gameData = new GameData(assets);
	// The character gets its own key light instead of the scene's
	const applyCharacterLighting = (): void => {
		const lighting = viewer.lighting;
		lighting.ambient.set(0.3, 0.29, 0.27);
		lighting.lights[0]?.color.set(1.15, 1.08, 0.98);
		lighting.lights[0]?.direction.set(0.3, 0.6, 0.75).normalize();
		lighting.lights[1]?.color.set(0.22, 0.28, 0.38);
		lighting.lights[1]?.direction.set(-0.45, 0.3, 0.8).normalize();
		lighting.lights[2]?.color.setScalar(0);
	};
	// The Night Elf scene behind every character; a left-drag turns the character.
	viewer.staticCamera = true;
	new BackdropBuilder(assets, gameData, viewer.backdropLighting)
		.build(4, 1)
		.then((backdrop) => {
			if (!backdrop) return;
			const dim = 0.45;
			const scale = (c: [number, number, number]): [number, number, number] =>
				[c[0] * dim, c[1] * dim, c[2] * dim];
			backdrop.lighting.ambient = scale(backdrop.lighting.ambient);
			for (const light of backdrop.lighting.lights) light.color = scale(light.color);
			if (backdrop.lighting.fog) backdrop.lighting.fog.color = scale(backdrop.lighting.fog.color);
			viewer.setBackdrop(backdrop.instance, backdrop.lighting);
			applyCharacterLighting();
			homeQuat = viewer.backdropCamera.quaternion.clone();
			sceneFov = (viewer as unknown as { backdropFov: number }).backdropFov;
			applyFraming();
		})
		.catch((error: unknown) => {
			console.error("armory backdrop:", error);
			showModelError("The scene behind the character could not be loaded.");
		});

	const builder = new CharacterBuilder(assets, gameData, viewer.lighting);
	mountInstance(viewer, () => builder.build(payload), {
		backdropAttachment: BACKDROP_CHARACTER_ATTACHMENT,
		onError: (error: unknown) => {
			console.error("armory viewer:", error);
			showModelError("The 3D character could not be loaded. The equipment list still shows everything the character wears.");
		},
		onLoad: (instance) => {
			applyCharacterLighting();
			// Bring every race to the same on-screen height
			const box = new Box3().setFromObject(instance);
			const height = box.max.y - box.min.y;
			// The core's declaration does not surface the Object3D scale,
			// though M2Instance extends Object3D at runtime.
			(instance as unknown as Object3D).scale.multiplyScalar(height > 0 ? CHAR_TARGET_HEIGHT / height : 1.18);
			// Pre-roll two seconds at 60 fps so particle emitters and
			// ribbons on the equipped models (and their enchant
			// visuals) are already spawned on first paint; the live
			// loop then keeps them playing.
			viewer.seek(120);
		},
	});
}
