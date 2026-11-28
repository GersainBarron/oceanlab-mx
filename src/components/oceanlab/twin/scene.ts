// OceanLab MX · Escena 3D del gemelo digital (Fase 3). Three.js.
// El mar se dibuja en la GPU con las MISMAS componentes de oleaje que integra el motor C++,
// así la boya y la superficie que se ven son coherentes. Todo es SIMULACIÓN.
import * as THREE from 'three';
import { OrbitControls } from 'three/examples/jsm/controls/OrbitControls.js';

export const MAX_WAVES = 48;
export type WaveComp = { a: number; omega: number; k: number; dir: number; phase: number };
export type View = 'exterior' | 'underwater' | 'cutaway' | 'instruments' | 'engineering' | 'physics' | 'telemetry';

const OCEAN_VERT = /* glsl */ `
  #define N ${MAX_WAVES}
  uniform float uTime;
  uniform int uCount;
  uniform vec4 uWave[N];   // a, k, dir (rumbo de propagación, rad), fase
  uniform float uOmega[N];
  varying vec3 vNormal;
  varying vec3 vWorld;
  void main() {
    vec3 p = position;          // plano XZ: x = este, z = sur
    float east = p.x, north = -p.z;
    float h = 0.0, sx = 0.0, sy = 0.0;
    for (int i = 0; i < N; i++) {
      if (i >= uCount) break;
      vec4 w = uWave[i];
      float ux = sin(w.z), uy = cos(w.z);
      float arg = w.y * (east * ux + north * uy) - uOmega[i] * uTime + w.w;
      h += w.x * cos(arg);
      float s = -w.x * w.y * sin(arg);
      sx += s * ux; sy += s * uy;
    }
    p.y += h;
    // normal de z = η(x, y): (−∂η/∂este, 1, +∂η/∂norte) en coordenadas de Three (z = −norte)
    vNormal = normalize(vec3(-sx, 1.0, sy));
    vec4 world = modelMatrix * vec4(p, 1.0);
    vWorld = world.xyz;
    gl_Position = projectionMatrix * viewMatrix * world;
  }`;

const OCEAN_FRAG = /* glsl */ `
  uniform vec3 uSun;
  uniform vec3 uDeep;
  uniform vec3 uShallow;
  uniform vec3 uSky;
  uniform float uLight;
  varying vec3 vNormal;
  varying vec3 vWorld;
  void main() {
    vec3 n = normalize(vNormal);
    vec3 v = normalize(cameraPosition - vWorld);
    bool under = cameraPosition.y < 0.0;
    if (under) n = -n;
    float fres = pow(1.0 - max(dot(n, v), 0.0), 4.0);
    vec3 base = mix(uDeep, uShallow, clamp(n.y * 0.6, 0.0, 1.0));
    vec3 col = mix(base, uSky, under ? 0.15 : fres * 0.65);
    vec3 h = normalize(normalize(uSun) + v);
    col += vec3(1.0, 0.95, 0.85) * pow(max(dot(n, h), 0.0), 180.0) * 0.9 * uLight;
    float dist = length(cameraPosition - vWorld);
    col = mix(col, uSky * 0.9, smoothstep(120.0, 380.0, dist));
    gl_FragColor = vec4(col * (0.35 + 0.65 * uLight), under ? 0.85 : 1.0);
  }`;

export class TwinScene {
  readonly renderer: THREE.WebGLRenderer;
  readonly scene = new THREE.Scene();
  readonly camera: THREE.PerspectiveCamera;
  readonly controls: OrbitControls;
  private ocean: THREE.Mesh;
  private oceanMat: THREE.ShaderMaterial;
  private tiltGroup = new THREE.Group();
  private yawGroup = new THREE.Group();
  private hullMats: THREE.Material[] = [];
  private cageMat!: THREE.MeshStandardMaterial;
  private internals = new THREE.Group();
  private flag: THREE.Mesh;
  private arrows: Record<string, THREE.ArrowHelper> = {};
  private sun: THREE.DirectionalLight;
  private hemi: THREE.HemisphereLight;
  private clip = new THREE.Plane(new THREE.Vector3(-1, 0, 0), 0);
  private view: View = 'exterior';
  readonly anchors: Record<string, THREE.Object3D> = {};
  diameter = 3;

  constructor(private canvas: HTMLCanvasElement) {
    this.renderer = new THREE.WebGLRenderer({ canvas, antialias: true, powerPreference: 'low-power' });
    this.renderer.setPixelRatio(Math.min(2, window.devicePixelRatio || 1));
    this.renderer.localClippingEnabled = true;
    this.scene.background = new THREE.Color(0x0a1830);
    this.scene.fog = new THREE.Fog(0x0a1830, 150, 420);
    this.camera = new THREE.PerspectiveCamera(45, 16 / 9, 0.1, 1200);
    this.camera.position.set(11, 5, 13);
    this.controls = new OrbitControls(this.camera, canvas);
    this.controls.target.set(0, 1, 0);
    this.controls.enableDamping = true;
    this.controls.maxDistance = 120;
    this.controls.minDistance = 3;

    this.hemi = new THREE.HemisphereLight(0xbfd8ff, 0x0b2340, 0.9);
    this.sun = new THREE.DirectionalLight(0xfff1dc, 1.6);
    this.sun.position.set(40, 60, 20);
    this.scene.add(this.hemi, this.sun);

    // Mar
    const geo = new THREE.PlaneGeometry(420, 420, 260, 260);
    geo.rotateX(-Math.PI / 2);
    this.oceanMat = new THREE.ShaderMaterial({
      vertexShader: OCEAN_VERT, fragmentShader: OCEAN_FRAG, side: THREE.DoubleSide, transparent: true,
      uniforms: {
        uTime: { value: 0 }, uCount: { value: 0 },
        uWave: { value: Array.from({ length: MAX_WAVES }, () => new THREE.Vector4()) },
        uOmega: { value: new Array(MAX_WAVES).fill(0) },
        uSun: { value: this.sun.position.clone() },
        uDeep: { value: new THREE.Color(0x06304f) }, uShallow: { value: new THREE.Color(0x1b6f8f) }, uSky: { value: new THREE.Color(0x9fc3e0) },
        uLight: { value: 1 },
      },
    });
    this.ocean = new THREE.Mesh(geo, this.oceanMat);
    this.ocean.frustumCulled = false;
    this.scene.add(this.ocean);

    // Boya genérica (no reproduce ninguna boya real)
    this.scene.add(this.tiltGroup);
    this.tiltGroup.add(this.yawGroup);
    this.flag = this.buildBuoy();
    this.buildArrows();
    this.resize();
  }

  private mat(color: number, opts: Partial<THREE.MeshStandardMaterialParameters> = {}) {
    const m = new THREE.MeshStandardMaterial({ color, roughness: 0.55, metalness: 0.15, ...opts });
    this.hullMats.push(m);
    return m;
  }

  private buildBuoy(): THREE.Mesh {
    const g = this.yawGroup;
    const r = this.diameter / 2;
    const add = (mesh: THREE.Mesh, name?: string) => { g.add(mesh); if (name) this.anchors[name] = mesh; return mesh; };
    // Casco tipo disco: amarillo de señalización, franja de flotación.
    add(new THREE.Mesh(new THREE.CylinderGeometry(r, r * 0.92, 0.7, 48), this.mat(0xf2c230)), 'hull').position.y = 0.15;
    add(new THREE.Mesh(new THREE.CylinderGeometry(r * 1.01, r * 1.01, 0.08, 48), this.mat(0x1d2340))).position.y = -0.05;
    add(new THREE.Mesh(new THREE.CylinderGeometry(r * 0.7, r * 0.8, 0.12, 40), this.mat(0xe0b020))).position.y = 0.56;
    // Torre y mástil
    add(new THREE.Mesh(new THREE.CylinderGeometry(0.12, 0.35, 2.4, 12, 1, true), this.mat(0xd9dde3, { metalness: 0.6 }))).position.y = 1.8;
    add(new THREE.Mesh(new THREE.CylinderGeometry(0.035, 0.035, 1.2, 8), this.mat(0xcfd6de, { metalness: 0.7 })), 'antenna').position.y = 3.55;
    add(new THREE.Mesh(new THREE.SphereGeometry(0.09, 12, 8), this.mat(0xffd27a, { emissive: 0xffb000, emissiveIntensity: 0.8 })), 'light').position.y = 4.2;
    // Paneles solares en tres caras
    for (let i = 0; i < 3; i++) {
      const p = new THREE.Mesh(new THREE.BoxGeometry(0.7, 0.9, 0.03), this.mat(0x13284f, { metalness: 0.4, roughness: 0.25 }));
      const a = (i / 3) * Math.PI * 2;
      p.position.set(Math.sin(a) * 0.42, 1.7, Math.cos(a) * 0.42);
      p.rotation.set(0, a, 0);
      p.rotateX(-0.35);
      g.add(p);
      if (i === 0) this.anchors.solar = p;
    }
    // Anemómetro y veleta en la parte alta
    add(new THREE.Mesh(new THREE.CylinderGeometry(0.15, 0.15, 0.05, 16), this.mat(0xeeeeee)), 'anemometer').position.y = 3.05;
    const flag = new THREE.Mesh(new THREE.PlaneGeometry(0.7, 0.35), this.mat(0xff6a4d, { side: THREE.DoubleSide }));
    flag.position.set(0, 2.85, 0);
    g.add(flag);
    // Caja de electrónica y baterías (se ven en la vista de corte)
    const batt = new THREE.Mesh(new THREE.BoxGeometry(1.1, 0.35, 0.6), new THREE.MeshStandardMaterial({ color: 0x2d3a4f }));
    batt.position.set(0.2, 0.15, 0);
    const elec = new THREE.Mesh(new THREE.BoxGeometry(0.5, 0.3, 0.4), new THREE.MeshStandardMaterial({ color: 0x3c8f6a }));
    elec.position.set(-0.6, 0.2, 0.2);
    this.internals.add(batt, elec);
    this.anchors.battery = batt;
    this.anchors.electronics = elec;
    g.add(this.internals);
    // Jaula de sensores bajo el casco y línea de fondeo
    this.cageMat = this.mat(0x8a96a8, { wireframe: true });
    add(new THREE.Mesh(new THREE.CylinderGeometry(0.25, 0.25, 0.9, 12, 1, true), this.cageMat), 'ctd').position.y = -0.75;
    const line = new THREE.Mesh(new THREE.CylinderGeometry(0.02, 0.02, 30, 6), new THREE.MeshStandardMaterial({ color: 0x334155 }));
    line.position.y = -16;
    g.add(line);
    for (const m of this.hullMats) (m as THREE.MeshStandardMaterial).clippingPlanes = [];
    return flag;
  }

  private buildArrows() {
    const mk = (color: number) => { const a = new THREE.ArrowHelper(new THREE.Vector3(1, 0, 0), new THREE.Vector3(), 1, color, 0.35, 0.2); a.visible = false; this.scene.add(a); return a; };
    this.arrows.wind = mk(0x5fd4e6);
    this.arrows.current = mk(0xf0b45e);
    this.arrows.buoyancy = mk(0x9fe870);
  }

  setWaves(waves: WaveComp[]) {
    const u = this.oceanMat.uniforms;
    const n = Math.min(MAX_WAVES, waves.length);
    for (let i = 0; i < MAX_WAVES; i++) {
      const w = waves[i];
      (u.uWave.value[i] as THREE.Vector4).set(w?.a ?? 0, w?.k ?? 0, w?.dir ?? 0, w?.phase ?? 0);
      u.uOmega.value[i] = w?.omega ?? 0;
    }
    u.uCount.value = n;
  }

  /** Iluminación según la radiación de onda corta (W/m²): de noche la escena se oscurece. */
  setDaylight(shortwave: number | null) {
    const l = shortwave == null ? 0.85 : Math.min(1, 0.32 + shortwave / 700);
    this.oceanMat.uniforms.uLight.value = l;
    this.sun.intensity = 0.2 + 1.6 * l;
    this.hemi.intensity = 0.35 + 0.6 * l;
    const bg = new THREE.Color(0x020814).lerp(new THREE.Color(0x0a1830), l);
    this.scene.background = bg;
    (this.scene.fog as THREE.Fog).color = bg;
  }

  setView(v: View) {
    this.view = v;
    const cut = v === 'cutaway';
    for (const m of this.hullMats) {
      const sm = m as THREE.MeshStandardMaterial;
      sm.clippingPlanes = cut ? [this.clip] : [];
      sm.wireframe = v === 'engineering' || sm === this.cageMat; // la jaula de sensores siempre es una malla
      sm.side = cut ? THREE.DoubleSide : THREE.FrontSide;
      sm.needsUpdate = true;
    }
    this.internals.visible = cut || v === 'engineering';
    for (const a of Object.values(this.arrows)) a.visible = v === 'engineering' || v === 'physics';
    const presets: Record<View, [number, number, number, number]> = {
      exterior: [7, 3.2, 8.5, 1.3], underwater: [7, -5, 9, -1], cutaway: [0.5, 2.5, 7, 0.3],
      instruments: [3.2, 3.2, 4.2, 2.2], engineering: [9, 4, 9, 1], physics: [14, 3, 0, 0.5], telemetry: [8, 6, 10, 1.5],
    };
    const [x, y, z, ty] = presets[v];
    this.camera.position.set(x, y, z);
    this.controls.target.set(0, ty, 0);
    this.scene.fog = v === 'underwater' ? new THREE.Fog(0x05324a, 2, 45) : new THREE.Fog((this.scene.background as THREE.Color).getHex(), 150, 420);
  }
  getView() { return this.view; }

  /** Pose de la boya: heave z [m], inclinaciones hacia el este y el norte [rad], guiñada [rad desde el norte]. */
  setPose(t: number, z: number, tiltE: number, tiltN: number, yaw: number, forces: { wind: [number, number]; current: [number, number]; buoyancy: number }) {
    this.oceanMat.uniforms.uTime.value = t;
    this.tiltGroup.position.y = z;
    this.tiltGroup.rotation.set(-tiltN, 0, -tiltE, 'XYZ');
    this.yawGroup.rotation.y = -yaw;
    // La bandera apunta hacia donde sopla el viento (en el marco de la boya, la proa mira al viento).
    this.flag.rotation.y = Math.PI / 2;
    this.flag.position.x = 0.35;
    const setArrow = (a: THREE.ArrowHelper, origin: THREE.Vector3, vec: THREE.Vector3, scale: number) => {
      const len = vec.length();
      a.position.copy(origin);
      if (len > 1e-6) a.setDirection(vec.clone().normalize());
      a.setLength(Math.max(0.3, Math.min(6, len * scale)), 0.3, 0.18);
    };
    // vectores en coordenadas de Three: x = este, z = −norte
    setArrow(this.arrows.wind, new THREE.Vector3(0, z + 3, 0), new THREE.Vector3(forces.wind[0], 0, -forces.wind[1]), 0.02);
    setArrow(this.arrows.current, new THREE.Vector3(0, z - 0.8, 0), new THREE.Vector3(forces.current[0], 0, -forces.current[1]), 0.02);
    setArrow(this.arrows.buoyancy, new THREE.Vector3(0, z - 0.3, 0), new THREE.Vector3(0, forces.buoyancy, 0), 0.0006);
  }

  resize() {
    const r = this.canvas.getBoundingClientRect();
    const w = Math.max(1, r.width), h = Math.max(1, r.height);
    this.renderer.setSize(w, h, false);
    this.camera.aspect = w / h;
    this.camera.updateProjectionMatrix();
  }

  render() {
    this.controls.update();
    this.renderer.render(this.scene, this.camera);
  }

  /** Proyección a pantalla para las etiquetas de instrumentación. */
  screenOf(obj: THREE.Object3D): [number, number, boolean] {
    const v = new THREE.Vector3();
    obj.getWorldPosition(v);
    v.project(this.camera);
    const r = this.canvas.getBoundingClientRect();
    return [((v.x + 1) / 2) * r.width, ((1 - v.y) / 2) * r.height, v.z < 1];
  }

  dispose() {
    this.renderer.dispose();
    this.controls.dispose();
  }
}
