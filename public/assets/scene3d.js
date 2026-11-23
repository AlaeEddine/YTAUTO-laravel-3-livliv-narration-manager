/**
 * Three.js sci-fi ambience for the narration scene (vendored locally, MIT).
 *
 * The 2D render loop stays authoritative: every frame we render this WebGL
 * layer at a fixed time t and composite it into the stage canvas. Motion is
 * a pure function of t (no physics, no clock), so a re-rendered frame is
 * always identical. The layout is seeded per video: two offers never share
 * the same floating objects, colours or depth rhythm.
 */
import * as THREE from './vendor/three.module.min.js';

const RESOLUTION = 0.5;

function seeded(seed) {
    let state = seed >>> 0;

    return () => {
        state = (state + 0x6D2B79F5) >>> 0;
        let value = state;
        value = Math.imul(value ^ (value >>> 15), value | 1);
        value ^= value + Math.imul(value ^ (value >>> 7), value | 61);

        return ((value ^ (value >>> 14)) >>> 0) / 4294967296;
    };
}

function toColor(value, fallback) {
    try {
        return new THREE.Color(/^#[0-9a-f]{6}$/i.test(value || '') ? value : fallback);
    } catch {
        return new THREE.Color(fallback);
    }
}

export function createScene3d({ width, height, palette, energy = 0.55, mood = 'energetic', sector = 'briefcase', seed = 7 }) {
    let renderer;

    try {
        renderer = new THREE.WebGLRenderer({
            alpha: true,
            antialias: true,
            preserveDrawingBuffer: true,
            powerPreference: 'high-performance',
        });
    } catch {
        return null;
    }

    const w = Math.round(width * RESOLUTION);
    const h = Math.round(height * RESOLUTION);
    renderer.setPixelRatio(1);
    renderer.setSize(w, h, false);
    renderer.setClearColor(0x000000, 0);
    renderer.outputColorSpace = THREE.SRGBColorSpace;

    const scene = new THREE.Scene();
    const camera = new THREE.PerspectiveCamera(42, w / h, 0.1, 90);
    camera.position.set(0, 0, 13);
    camera.lookAt(0, 0, 0);

    const viewH = 2 * camera.position.z * Math.tan((camera.fov * Math.PI) / 360);
    const viewW = viewH * camera.aspect;

    const random = seeded(seed);
    const calm = mood === 'calm';
    const dark = toColor(palette.bg1, '#05070D');
    const primary = toColor(palette.primary, '#19C6B5');
    const accent = toColor(palette.accent, '#FFB703');
    const ink = toColor(palette.text, '#F4F7FB');

    // Distance fades into the stage's own background: cheap, convincing depth.
    scene.fog = new THREE.FogExp2(dark.getHex(), 0.016);

    // ---- lighting: one cold key, two coloured rims, a whisper of ambient.
    // Standard materials need real lights to read as volumes instead of the
    // flat wireframes the old scene rendered.
    scene.add(new THREE.AmbientLight(0xffffff, 0.55));

    const hemi = new THREE.HemisphereLight(primary.getHex(), dark.getHex(), 0.5);
    scene.add(hemi);

    const key = new THREE.DirectionalLight(0xffffff, 1.05);
    key.position.set(-5, 8, 10);
    scene.add(key);

    const rimAccent = new THREE.PointLight(accent.getHex(), 42, 45);
    rimAccent.position.set(6, -3, 6);
    scene.add(rimAccent);

    const rimPrimary = new THREE.PointLight(primary.getHex(), 30, 45);
    rimPrimary.position.set(-7, 4, 3);
    scene.add(rimPrimary);

    // ---- deep-space backdrop: two star layers at different depths + a far
    // planet with a tilted ring. Camera drift makes both parallax.
    const starLayers = [];

    for (const [count, spread, size, opacity, spin] of [
        [820, [46, 28, 40], 0.05, 0.5, 0.006],
        [240, [22, 14, 16], 0.08, 0.35, 0.014],
    ]) {
        const positions = [];

        for (let i = 0; i < count * 3; i += 3) {
            positions.push(
                (random() - 0.5) * spread[0],
                (random() - 0.5) * spread[1],
                -8 - random() * spread[2]
            );
        }

        const geometry = new THREE.BufferGeometry();
        geometry.setAttribute('position', new THREE.Float32BufferAttribute(positions, 3));
        const stars = new THREE.Points(
            geometry,
            new THREE.PointsMaterial({
                color: ink.clone().lerp(accent, 0.18),
                size,
                transparent: true,
                opacity,
                depthWrite: false,
                blending: THREE.AdditiveBlending,
                sizeAttenuation: true,
            })
        );
        scene.add(stars);
        starLayers.push({ stars, spin, phase: random() * Math.PI * 2 });
    }

    const planet = new THREE.Mesh(
        new THREE.SphereGeometry(4.2, 40, 28),
        new THREE.MeshStandardMaterial({
            color: dark.clone().lerp(primary, 0.26),
            emissive: primary.clone().multiplyScalar(0.18),
            metalness: 0.1,
            roughness: 0.92,
            transparent: true,
            opacity: 0.85,
        })
    );
    planet.position.set(-viewW * 0.42, viewH * 0.34, -20);
    planet.scale.setScalar(0.72);
    scene.add(planet);

    const planetRing = new THREE.Mesh(
        new THREE.TorusGeometry(4.8, 0.03, 8, 140),
        new THREE.MeshBasicMaterial({
            color: accent,
            transparent: true,
            opacity: 0.3,
            depthWrite: false,
            blending: THREE.AdditiveBlending,
        })
    );
    planetRing.position.copy(planet.position);
    planetRing.rotation.set(Math.PI * 0.44, 0.18, 0.22);
    scene.add(planetRing);

    // ---- floating solids chosen by the offer's sector. Real volumes with
    // lit faces and neon edges, slowly tumbling and drifting in depth.
    const shapeSets = {
        truck: ['ring', 'cube', 'sphere'],
        car: ['ring', 'cube', 'sphere'],
        factory: ['cube', 'octa', 'ring'],
        hammer: ['cube', 'octa', 'icosa'],
        wrench: ['ring', 'cube', 'icosa'],
        chef: ['sphere', 'cube'],
        shield: ['octa', 'cube'],
        broom: ['sphere', 'cube'],
        cash: ['ring', 'cube', 'octa'],
        megaphone: ['icosa', 'cube', 'ring'],
        stethoscope: ['sphere', 'ring', 'cube'],
        briefcase: ['cube', 'icosa', 'ring'],
    };
    const shapes = shapeSets[sector] || shapeSets.briefcase;
    const geometries = {
        cube: new THREE.BoxGeometry(1, 1, 1),
        octa: new THREE.OctahedronGeometry(1, 0),
        icosa: new THREE.IcosahedronGeometry(1, 0),
        sphere: new THREE.SphereGeometry(1, 24, 16),
        ring: new THREE.TorusGeometry(1, 0.16, 12, 56),
        knot: new THREE.TorusKnotGeometry(0.8, 0.24, 64, 10),
    };
    const tints = [
        primary.clone(),
        accent.clone(),
        primary.clone().lerp(ink, 0.3),
        accent.clone().lerp(ink, 0.25),
        primary.clone().lerp(accent, 0.5),
    ];
    const solids = [];
    const count = Math.round((calm ? 9 : 13) + energy * 5);
    const zone = () => {
        // Quiet peripheries: left column, top band, far background, right
        // edge. The card/headline block and the avatar stay clear so every
        // floating object reads as depth, never as clutter over the type.
        const roll = random();

        if (roll < 0.5) {
            return { x: -viewW * (0.3 + random() * 0.24), y: viewH * (random() - 0.35) * 0.9 };
        }

        if (roll < 0.7) {
            return { x: viewW * (random() - 0.5) * 0.76, y: viewH * (0.3 + random() * 0.2) };
        }

        if (roll < 0.88) {
            return {
                x: (random() < 0.5 ? -1 : 1) * viewW * (0.26 + random() * 0.3),
                y: viewH * (random() - 0.5) * 1.0,
            };
        }

        return { x: viewW * (0.36 + random() * 0.16), y: viewH * (0.16 + random() * 0.28) };
    };

    for (let i = 0; i < count; i++) {
        const kind = i === 0 && random() < 0.5 ? 'knot' : shapes[i % shapes.length];
        const geometry = geometries[kind];
        const tint = tints[Math.floor(random() * tints.length)];
        const material = new THREE.MeshStandardMaterial({
            color: tint,
            metalness: 0.62,
            roughness: 0.22,
            emissive: tint,
            emissiveIntensity: 0.3,
            flatShading: kind === 'cube' || kind === 'octa' || kind === 'icosa',
            transparent: true,
            opacity: 0.82 + random() * 0.16,
            depthWrite: false,
        });
        const mesh = new THREE.Mesh(geometry, material);
        const edges = new THREE.LineSegments(
            new THREE.EdgesGeometry(geometry, 20),
            new THREE.LineBasicMaterial({
                color: accent.clone().lerp(ink, random() * 0.35),
                transparent: true,
                opacity: 0.55 + random() * 0.25,
                depthWrite: false,
                blending: THREE.AdditiveBlending,
            })
        );
        mesh.add(edges);

        const spot = zone();
        const size = 0.34 + random() * 0.5;
        mesh.scale.setScalar(size);
        mesh.position.set(spot.x, spot.y, -4 - random() * 7);

        solids.push({
            mesh,
            edges,
            material,
            baseX: mesh.position.x,
            baseY: mesh.position.y,
            baseZ: mesh.position.z,
            baseOpacity: material.opacity,
            phase: random() * Math.PI * 2,
            spinX: (random() < 0.5 ? -1 : 1) * (0.12 + random() * 0.45),
            spinY: (random() < 0.5 ? -1 : 1) * (0.1 + random() * 0.4),
            spinZ: (random() < 0.5 ? -1 : 1) * (0.06 + random() * 0.28),
            bob: 0.12 + random() * 0.35,
            drift: 0.1 + random() * 0.32,
            depth: 0.5 + random() * 1.4,
        });
        scene.add(mesh);
    }

    // ---- two distant monoliths: large, slow, half-swallowed by the fog so
    // the field reads as deep space instead of a flat decal sheet.
    for (const [kind, x, y, z, size, tint] of [
        ['icosa', -viewW * 0.44, -viewH * 0.34, -14, 2.6, primary],
        ['cube', viewW * 0.5, viewH * 0.34, -13, 1.9, accent],
    ]) {
        const material = new THREE.MeshStandardMaterial({
            color: tint,
            metalness: 0.72,
            roughness: 0.25,
            emissive: tint,
            emissiveIntensity: 0.2,
            flatShading: true,
            transparent: true,
            opacity: 0.42,
            depthWrite: false,
        });
        const mesh = new THREE.Mesh(geometries[kind], material);
        mesh.scale.setScalar(size);
        mesh.position.set(x, y, z);
        const edges = new THREE.LineSegments(
            new THREE.EdgesGeometry(geometries[kind], 18),
            new THREE.LineBasicMaterial({
                color: accent.clone().lerp(ink, 0.2),
                transparent: true,
                opacity: 0.4,
                depthWrite: false,
                blending: THREE.AdditiveBlending,
            })
        );
        mesh.add(edges);
        solids.push({
            mesh,
            edges,
            material,
            baseX: x,
            baseY: y,
            baseZ: z,
            baseOpacity: 0.42,
            phase: random() * Math.PI * 2,
            spinX: 0.05 + random() * 0.06,
            spinY: 0.04 + random() * 0.05,
            spinZ: 0.02 + random() * 0.03,
            bob: 0.1,
            drift: 0.06 + random() * 0.06,
            depth: 0.4,
        });
        scene.add(mesh);
    }

    // ---- two hologram rings anchoring the lower-left band
    const rings = [];

    for (const [radius, tint, opacity, z] of [
        [1.35, primary, 0.26, -4.2],
        [0.82, accent, 0.22, -3.2],
    ]) {
        const ring = new THREE.Mesh(
            new THREE.TorusGeometry(radius, 0.014, 8, 140),
            new THREE.MeshBasicMaterial({
                color: tint,
                transparent: true,
                opacity,
                depthWrite: false,
                blending: THREE.AdditiveBlending,
            })
        );
        ring.position.set(-viewW * 0.34, -viewH * 0.3, z);
        scene.add(ring);
        rings.push({ ring, speed: radius > 2 ? 0.12 : -0.18, baseOpacity: opacity });
    }

    // ---- fine dust for near-field depth
    const dust = [];
    const dustCount = Math.round((calm ? 160 : 260) + energy * 120);

    for (let i = 0; i < dustCount; i++) {
        dust.push(
            (random() - 0.5) * viewW * 1.2,
            (random() - 0.5) * viewH * 1.15,
            -6 + random() * 9
        );
    }

    const dustGeometry = new THREE.BufferGeometry();
    dustGeometry.setAttribute('position', new THREE.Float32BufferAttribute(dust, 3));
    const dustField = new THREE.Points(
        dustGeometry,
        new THREE.PointsMaterial({
            color: ink.clone().lerp(primary, 0.35),
            size: 0.035,
            transparent: true,
            opacity: 0.3,
            depthWrite: false,
            blending: THREE.AdditiveBlending,
            sizeAttenuation: true,
        })
    );
    scene.add(dustField);

    const canvas = renderer.domElement;

    return {
        canvas,
        render(t, loudness = 0) {
            const pulse = Math.min(1, Math.max(0, loudness));

            // A slow orbital drift around the whole set: every object moves
            // against the others, which is what reads as real 3D.
            const orbit = t * 0.045;
            camera.position.x = Math.sin(orbit) * 0.75;
            camera.position.y = Math.cos(orbit * 0.8) * 0.4;
            camera.position.z = 13 + Math.sin(t * 0.09) * 0.85;
            camera.lookAt(0, 0.05, 0);

            for (const solid of solids) {
                solid.mesh.rotation.x = t * solid.spinX + solid.phase;
                solid.mesh.rotation.y = t * solid.spinY + solid.phase * 0.7;
                solid.mesh.rotation.z = t * solid.spinZ;
                solid.mesh.position.x = solid.baseX + Math.cos(t * solid.drift + solid.phase) * solid.bob * 0.6;
                solid.mesh.position.y = solid.baseY + Math.sin(t * solid.drift + solid.phase) * solid.bob;
                solid.mesh.position.z = solid.baseZ + Math.sin(t * 0.16 + solid.phase) * solid.depth;
                solid.material.opacity = Math.min(1, solid.baseOpacity * (0.9 + pulse * 0.18));
                solid.material.emissiveIntensity = 0.24 + pulse * 0.5;
                solid.edges.material.opacity = Math.min(1, 0.5 + pulse * 0.4);
            }

            for (const { ring, speed, baseOpacity } of rings) {
                ring.rotation.x = Math.PI * 0.36 + Math.sin(t * 0.13) * 0.22;
                ring.rotation.z = t * speed;
                ring.rotation.y = Math.sin(t * 0.09) * 0.35;
                ring.material.opacity = baseOpacity * (0.85 + pulse * 0.6);
            }

            planet.rotation.y = t * 0.02;
            planetRing.rotation.z = 0.22 + t * 0.035;
            planetRing.material.opacity = 0.18 + pulse * 0.12;

            for (const layer of starLayers) {
                layer.stars.rotation.y = t * layer.spin + layer.phase;
                layer.stars.rotation.z = t * layer.spin * 0.35;
            }

            dustField.rotation.y = Math.sin(t * 0.03) * 0.08;
            dustField.rotation.z = t * 0.006;
            rimAccent.intensity = 38 + pulse * 34;
            rimPrimary.intensity = 28 + pulse * 20;

            renderer.render(scene, camera);
        },
    };
}
