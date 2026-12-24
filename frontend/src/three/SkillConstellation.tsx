import { useEffect, useRef } from 'react'
import * as THREE from 'three'

/**
 * The "skill constellation": the product idea drawn in 3D.
 *  - teal ring   = skills found in a resume (evidence)
 *  - violet ring = skills a job asks for
 *  - beams       = a requirement backed by evidence (a match)
 *  - amber nodes = requirements with no evidence yet (gaps)
 * Plain three.js (no react-three-fiber) so the chunk stays small. The scene pauses
 * off-screen and in background tabs, and renders one still frame for reduced motion.
 */

export type ConstellationProps = {
  variant?: 'hero' | 'panel'
}

type Kind = 'match' | 'extra' | 'need' | 'gap'
type NodeSpec = { name: string; kind: Kind; label?: boolean }

const COLORS: Record<Kind | 'core' | 'coreAlt', string> = {
  match: '#2dd4bf',
  extra: '#5eead4',
  need: '#937dff',
  gap: '#fbbf24',
  core: '#7659ff',
  coreAlt: '#2dd4bf',
}
const STAR_COLORS = ['#ffffff', '#d6cfff', '#a5f3e4', '#b7a9ff']

// Ring 0: a fictional resume. Ring 1: a fictional job. Order spreads the beams around the core.
const RESUME: NodeSpec[] = [
  { name: 'Python', kind: 'match', label: true },
  { name: 'FastAPI', kind: 'extra' },
  { name: 'SQL', kind: 'match' },
  { name: 'Git', kind: 'extra' },
  { name: 'React', kind: 'match', label: true },
  { name: 'Pandas', kind: 'extra' },
  { name: 'Docker', kind: 'match', label: true },
  { name: 'REST APIs', kind: 'extra' },
]
const JOB: NodeSpec[] = [
  { name: 'Kubernetes', kind: 'gap', label: true },
  { name: 'Python', kind: 'need' },
  { name: 'AWS', kind: 'gap', label: true },
  { name: 'SQL', kind: 'need' },
  { name: 'TypeScript', kind: 'gap' },
  { name: 'React', kind: 'need' },
  { name: 'CI/CD', kind: 'gap' },
  { name: 'Docker', kind: 'need' },
]
const PANEL_LABELS = new Set(['Python', 'Docker', 'Kubernetes'])

const RINGS = [
  { radius: 3.0, tilt: new THREE.Euler(1.12, 0.1, 0.38), speed: 0.16 },
  { radius: 3.45, tilt: new THREE.Euler(1.95, -0.15, -0.55), speed: -0.11 },
]

function srgb(hex: string): [number, number, number] {
  const n = parseInt(hex.slice(1), 16)
  return [((n >> 16) & 255) / 255, ((n >> 8) & 255) / 255, (n & 255) / 255]
}

function reducedMotion() {
  return window.matchMedia?.('(prefers-reduced-motion: reduce)').matches ?? false
}

/** Soft glowing points with per-point size, colour and alpha. Writes sRGB directly. */
function glowMaterial(pixelRatio: number) {
  return new THREE.ShaderMaterial({
    uniforms: {
      uPixelRatio: { value: pixelRatio },
      uScale: { value: 1 },
      uTime: { value: 0 },
      uTwinkle: { value: 0 },
    },
    vertexShader: /* glsl */ `
      attribute float aSize;
      attribute vec3 aColor;
      attribute float aAlpha;
      attribute float aPhase;
      uniform float uPixelRatio;
      uniform float uScale;
      uniform float uTime;
      uniform float uTwinkle;
      varying vec3 vColor;
      varying float vAlpha;
      void main() {
        vColor = aColor;
        vAlpha = aAlpha * (1.0 - uTwinkle * 0.5 * (1.0 + sin(uTime * 1.7 + aPhase)));
        vec4 mv = modelViewMatrix * vec4(position, 1.0);
        gl_PointSize = aSize * uScale * uPixelRatio * (100.0 / -mv.z);
        gl_Position = projectionMatrix * mv;
      }`,
    fragmentShader: /* glsl */ `
      varying vec3 vColor;
      varying float vAlpha;
      void main() {
        float d = length(gl_PointCoord - 0.5);
        if (d > 0.5) discard;
        float core = smoothstep(0.14, 0.0, d);
        float halo = pow(1.0 - d * 2.0, 2.6);
        float a = clamp(core * 0.95 + halo * 0.55, 0.0, 1.0) * vAlpha;
        gl_FragColor = vec4(vColor + core * 0.45, a);
      }`,
    transparent: true,
    depthWrite: false,
    blending: THREE.AdditiveBlending,
  })
}

function pointsGeometry(count: number) {
  const g = new THREE.BufferGeometry()
  g.setAttribute('position', new THREE.BufferAttribute(new Float32Array(count * 3), 3))
  g.setAttribute('aColor', new THREE.BufferAttribute(new Float32Array(count * 3), 3))
  g.setAttribute('aSize', new THREE.BufferAttribute(new Float32Array(count), 1))
  g.setAttribute('aAlpha', new THREE.BufferAttribute(new Float32Array(count), 1))
  g.setAttribute('aPhase', new THREE.BufferAttribute(new Float32Array(count), 1))
  return g
}

/** Nodes that get an HTML label for this variant (same list on every render). */
function labelledNodes(variant: 'hero' | 'panel') {
  const show = (n: NodeSpec) => (variant === 'hero' ? !!n.label : PANEL_LABELS.has(n.name) && n.kind !== 'need')
  return [...RESUME.map((n, i) => ({ n, ring: 0, i })), ...JOB.map((n, i) => ({ n, ring: 1, i }))].filter(({ n }) =>
    show(n),
  )
}

export default function SkillConstellation({ variant = 'hero' }: ConstellationProps) {
  const wrapRef = useRef<HTMLDivElement>(null)
  const labelRefs = useRef<(HTMLDivElement | null)[]>([])
  const labelled = labelledNodes(variant)

  useEffect(() => {
    const labelled = labelledNodes(variant)
    const wrap = wrapRef.current
    if (!wrap) return

    let renderer: THREE.WebGLRenderer
    try {
      renderer = new THREE.WebGLRenderer({ antialias: true, alpha: true, powerPreference: 'high-performance' })
    } catch {
      return // No WebGL: the parent's CSS gradient stays as the background.
    }

    const still = reducedMotion()
    const pixelRatio = Math.min(window.devicePixelRatio || 1, variant === 'hero' ? 2 : 1.75)
    renderer.setPixelRatio(pixelRatio)
    renderer.setClearColor(0x000000, 0)
    const canvas = renderer.domElement
    canvas.style.cssText = 'position:absolute;inset:0;width:100%;height:100%;display:block;opacity:0;transition:opacity 1.4s ease'
    wrap.prepend(canvas)

    const scene = new THREE.Scene()
    const camera = new THREE.PerspectiveCamera(42, 1, 0.1, 100)
    const baseZ = variant === 'hero' ? 11 : 10.5
    camera.position.set(0, 0, baseZ)

    const root = new THREE.Group()
    scene.add(root)

    // --- Background dust -------------------------------------------------------------
    const STARS = variant === 'hero' ? 1400 : 700
    const starGeo = pointsGeometry(STARS)
    {
      const pos = starGeo.getAttribute('position') as THREE.BufferAttribute
      const col = starGeo.getAttribute('aColor') as THREE.BufferAttribute
      const size = starGeo.getAttribute('aSize') as THREE.BufferAttribute
      const alpha = starGeo.getAttribute('aAlpha') as THREE.BufferAttribute
      const phase = starGeo.getAttribute('aPhase') as THREE.BufferAttribute
      for (let i = 0; i < STARS; i++) {
        const r = 5 + Math.pow(Math.random(), 0.6) * 14
        const theta = Math.random() * Math.PI * 2
        const phi = Math.acos(2 * Math.random() - 1)
        pos.setXYZ(i, r * Math.sin(phi) * Math.cos(theta), r * Math.sin(phi) * Math.sin(theta), r * Math.cos(phi) - 2)
        const [cr, cg, cb] = srgb(STAR_COLORS[i % STAR_COLORS.length])
        col.setXYZ(i, cr, cg, cb)
        size.setX(i, 0.12 + Math.random() * 0.32)
        alpha.setX(i, 0.25 + Math.random() * 0.6)
        phase.setX(i, Math.random() * Math.PI * 2)
      }
    }
    const starMat = glowMaterial(pixelRatio)
    starMat.uniforms.uTwinkle.value = 0.6
    const stars = new THREE.Points(starGeo, starMat)
    scene.add(stars)

    // --- Orbit rings -----------------------------------------------------------------
    const ringQuats = RINGS.map((r) => new THREE.Quaternion().setFromEuler(r.tilt))
    RINGS.forEach((ring, k) => {
      const pts: THREE.Vector3[] = []
      for (let i = 0; i <= 180; i++) {
        const a = (i / 180) * Math.PI * 2
        pts.push(new THREE.Vector3(Math.cos(a) * ring.radius, Math.sin(a) * ring.radius, 0).applyQuaternion(ringQuats[k]))
      }
      const line = new THREE.Line(
        new THREE.BufferGeometry().setFromPoints(pts),
        new THREE.LineBasicMaterial({
          color: k === 0 ? COLORS.match : COLORS.need,
          transparent: true,
          opacity: 0.22,
          blending: THREE.AdditiveBlending,
          depthWrite: false,
        }),
      )
      root.add(line)
    })

    // --- Skill nodes -----------------------------------------------------------------
    const nodes = [...RESUME.map((n, i) => ({ ...n, ring: 0, i })), ...JOB.map((n, i) => ({ ...n, ring: 1, i }))]
    const nodeGeo = pointsGeometry(nodes.length)
    const nodePos = nodeGeo.getAttribute('position') as THREE.BufferAttribute
    const nodeSize = nodeGeo.getAttribute('aSize') as THREE.BufferAttribute
    const baseSize = nodes.map((n) => (n.kind === 'extra' ? 1.7 : n.kind === 'gap' ? 2.5 : 2.9))
    nodes.forEach((n, i) => {
      const [r, g, b] = srgb(COLORS[n.kind])
      ;(nodeGeo.getAttribute('aColor') as THREE.BufferAttribute).setXYZ(i, r, g, b)
      ;(nodeGeo.getAttribute('aAlpha') as THREE.BufferAttribute).setX(i, n.kind === 'extra' ? 0.65 : 1)
      nodeSize.setX(i, baseSize[i])
    })
    root.add(new THREE.Points(nodeGeo, glowMaterial(pixelRatio)))

    // --- Match beams + travelling pulses ---------------------------------------------
    const pairs: [number, number][] = []
    nodes.forEach((a, ia) => {
      if (a.ring !== 0 || a.kind !== 'match') return
      const ib = nodes.findIndex((b) => b.ring === 1 && b.kind === 'need' && b.name === a.name)
      if (ib >= 0) pairs.push([ia, ib])
    })
    const beamGeo = new THREE.BufferGeometry()
    beamGeo.setAttribute('position', new THREE.BufferAttribute(new Float32Array(pairs.length * 6), 3))
    {
      const teal = new THREE.Color(COLORS.match)
      const violet = new THREE.Color(COLORS.need)
      const c = new Float32Array(pairs.length * 6)
      pairs.forEach((_, k) => {
        c.set([teal.r, teal.g, teal.b, violet.r, violet.g, violet.b], k * 6)
      })
      beamGeo.setAttribute('color', new THREE.BufferAttribute(c, 3))
    }
    const beamMat = new THREE.LineBasicMaterial({
      vertexColors: true,
      transparent: true,
      opacity: 0.5,
      blending: THREE.AdditiveBlending,
      depthWrite: false,
    })
    root.add(new THREE.LineSegments(beamGeo, beamMat))

    const pulseGeo = pointsGeometry(pairs.length * 2)
    pairs.forEach((_, k) => {
      for (const j of [0, 1]) {
        const [r, g, b] = srgb(j === 0 ? '#a5f3e4' : '#d6cfff')
        ;(pulseGeo.getAttribute('aColor') as THREE.BufferAttribute).setXYZ(k * 2 + j, r, g, b)
        ;(pulseGeo.getAttribute('aSize') as THREE.BufferAttribute).setX(k * 2 + j, j === 0 ? 1.5 : 1.1)
      }
    })
    const pulsePos = pulseGeo.getAttribute('position') as THREE.BufferAttribute
    const pulseAlpha = pulseGeo.getAttribute('aAlpha') as THREE.BufferAttribute
    root.add(new THREE.Points(pulseGeo, glowMaterial(pixelRatio)))

    // --- Match core --------------------------------------------------------------------
    const core = new THREE.Group()
    root.add(core)
    const inner = new THREE.Mesh(
      new THREE.IcosahedronGeometry(0.82, 1),
      new THREE.MeshBasicMaterial({
        color: COLORS.core,
        wireframe: true,
        transparent: true,
        opacity: 0.5,
        blending: THREE.AdditiveBlending,
        depthWrite: false,
      }),
    )
    const outer = new THREE.Mesh(
      new THREE.IcosahedronGeometry(1.28, 0),
      new THREE.MeshBasicMaterial({
        color: COLORS.coreAlt,
        wireframe: true,
        transparent: true,
        opacity: 0.16,
        blending: THREE.AdditiveBlending,
        depthWrite: false,
      }),
    )
    core.add(inner, outer)
    const glowGeo = pointsGeometry(2)
    ;[
      { c: COLORS.core, s: 15, a: 0.85 },
      { c: COLORS.coreAlt, s: 7, a: 0.55 },
    ].forEach((g, i) => {
      const [r, gg, b] = srgb(g.c)
      ;(glowGeo.getAttribute('aColor') as THREE.BufferAttribute).setXYZ(i, r, gg, b)
      ;(glowGeo.getAttribute('aSize') as THREE.BufferAttribute).setX(i, g.s)
      ;(glowGeo.getAttribute('aAlpha') as THREE.BufferAttribute).setX(i, g.a)
    })
    const glowMat = glowMaterial(pixelRatio)
    core.add(new THREE.Points(glowGeo, glowMat))

    // --- Layout + input ----------------------------------------------------------------
    let width = 1
    let height = 1
    const resize = () => {
      width = Math.max(1, wrap.clientWidth)
      height = Math.max(1, wrap.clientHeight)
      renderer.setSize(width, height, false)
      camera.aspect = width / height
      camera.updateProjectionMatrix()
      const wide = camera.aspect > 1.25
      if (variant === 'hero') {
        // Wide screens: sit right of the headline, fully inside the frame.
        root.position.set(wide ? 2.75 : 0, wide ? 0 : 0.6, 0)
        root.scale.setScalar(camera.aspect < 0.75 ? 0.72 : 0.86)
      } else {
        // Auth panel: upper part of a tall column, clear of the headline at the bottom.
        root.position.set(0, 0.9, 0)
        root.scale.setScalar(THREE.MathUtils.clamp(camera.aspect * 0.85, 0.55, 0.9))
      }
    }
    resize()

    const pointer = { x: 0, y: 0, tx: 0, ty: 0 }
    const onPointer = (e: PointerEvent) => {
      pointer.tx = (e.clientX / window.innerWidth) * 2 - 1
      pointer.ty = (e.clientY / window.innerHeight) * 2 - 1
    }

    // --- Frame ------------------------------------------------------------------------
    const tmp = new THREE.Vector3()
    const world = new THREE.Vector3()
    const labelWidths: number[] = []
    let t = 4.2 // start mid-orbit so the first (or only) frame is a good composition

    const update = (dt: number) => {
      t += dt
      const scroll = variant === 'hero' ? Math.min(1, window.scrollY / Math.max(1, height)) : 0

      nodes.forEach((n, i) => {
        const ring = RINGS[n.ring]
        const count = n.ring === 0 ? RESUME.length : JOB.length
        const a = (n.i / count) * Math.PI * 2 + t * ring.speed
        tmp.set(Math.cos(a) * ring.radius, Math.sin(a) * ring.radius, 0).applyQuaternion(ringQuats[n.ring])
        nodePos.setXYZ(i, tmp.x, tmp.y, tmp.z)
        if (n.kind === 'gap') nodeSize.setX(i, baseSize[i] * (1 + 0.28 * Math.sin(t * 2.4 + i)))
      })
      nodePos.needsUpdate = true
      nodeSize.needsUpdate = true

      const beam = beamGeo.getAttribute('position') as THREE.BufferAttribute
      pairs.forEach(([a, b], k) => {
        beam.setXYZ(k * 2, nodePos.getX(a), nodePos.getY(a), nodePos.getZ(a))
        beam.setXYZ(k * 2 + 1, nodePos.getX(b), nodePos.getY(b), nodePos.getZ(b))
        for (const j of [0, 1]) {
          const p = (t * (j === 0 ? 0.32 : 0.24) + k * 0.29 + j * 0.5) % 1
          const e = p * p * (3 - 2 * p)
          pulsePos.setXYZ(
            k * 2 + j,
            THREE.MathUtils.lerp(nodePos.getX(a), nodePos.getX(b), e),
            THREE.MathUtils.lerp(nodePos.getY(a), nodePos.getY(b), e),
            THREE.MathUtils.lerp(nodePos.getZ(a), nodePos.getZ(b), e),
          )
          pulseAlpha.setX(k * 2 + j, Math.sin(p * Math.PI) * 0.95)
        }
      })
      beam.needsUpdate = true
      pulsePos.needsUpdate = true
      pulseAlpha.needsUpdate = true
      beamMat.opacity = 0.38 + 0.14 * Math.sin(t * 1.3)

      inner.rotation.set(t * 0.12, t * 0.22, 0)
      outer.rotation.set(-t * 0.07, -t * 0.1, t * 0.05)
      const breathe = 1 + 0.045 * Math.sin(t * 1.6)
      core.scale.setScalar(breathe)
      glowMat.uniforms.uScale.value = 0.92 + 0.12 * Math.sin(t * 1.6)

      pointer.x += (pointer.tx - pointer.x) * 0.045
      pointer.y += (pointer.ty - pointer.y) * 0.045
      root.rotation.set(0.18 + pointer.y * 0.22 + scroll * 0.55, -0.25 + pointer.x * 0.38, 0)
      stars.rotation.set(pointer.y * 0.05, t * 0.012 + pointer.x * 0.08, 0)
      starMat.uniforms.uTime.value = t
      camera.position.z = baseZ + scroll * 2.4

      // Project labelled nodes to screen; fade the ones behind the core, and hide a label
      // (the farther one) whenever two would overlap or one would leave the frame.
      root.updateMatrixWorld()
      const placed: { x: number; y: number; w: number }[] = []
      labelled
        .map(({ ring, i }, k) => {
          const idx = ring === 0 ? i : RESUME.length + i
          world.set(nodePos.getX(idx), nodePos.getY(idx), nodePos.getZ(idx))
          root.localToWorld(world)
          const depth = THREE.MathUtils.clamp((world.z + 3.2) / 5, 0.08, 1)
          world.project(camera)
          return { k, depth, x: (world.x * 0.5 + 0.5) * width, y: (-world.y * 0.5 + 0.5) * height, behind: world.z > 1 }
        })
        .sort((a, b) => b.depth - a.depth)
        .forEach(({ k, depth, x, y, behind }) => {
          const el = labelRefs.current[k]
          if (!el) return
          const w = labelWidths[k] || (labelWidths[k] = el.offsetWidth)
          const lx = x + 14
          const clash = placed.some((p) => Math.abs(p.y - y) < 26 && lx < p.x + p.w + 8 && p.x < lx + w + 8)
          const outside = lx + w > width - 8 || lx < 8 || y < 16 || y > height - 16
          el.style.transform = `translate3d(${lx.toFixed(1)}px, ${y.toFixed(1)}px, 0) translateY(-50%) scale(${(0.82 + depth * 0.18).toFixed(3)})`
          const visible = !behind && !clash && !outside
          el.style.opacity = visible ? depth.toFixed(2) : '0'
          if (visible) placed.push({ x: lx, y, w })
        })
    }

    let last = performance.now()
    let running = false
    const frame = (now: number) => {
      const dt = Math.min(0.05, (now - last) / 1000)
      last = now
      update(dt)
      renderer.render(scene, camera)
    }
    const renderStill = () => {
      update(0)
      renderer.render(scene, camera)
    }
    const setRunning = (on: boolean) => {
      if (still || on === running) return
      running = on
      last = performance.now()
      renderer.setAnimationLoop(on ? frame : null)
    }

    let onScreen = true
    const io = new IntersectionObserver(([entry]) => {
      onScreen = entry.isIntersecting
      setRunning(onScreen && !document.hidden)
    })
    io.observe(wrap)
    const onVisibility = () => setRunning(onScreen && !document.hidden)
    document.addEventListener('visibilitychange', onVisibility)

    const ro = new ResizeObserver(() => {
      resize()
      if (still) renderStill()
    })
    ro.observe(wrap)

    if (!still) window.addEventListener('pointermove', onPointer, { passive: true })
    renderStill()
    setRunning(true)
    requestAnimationFrame(() => {
      canvas.style.opacity = '1'
    })

    return () => {
      renderer.setAnimationLoop(null)
      io.disconnect()
      ro.disconnect()
      document.removeEventListener('visibilitychange', onVisibility)
      window.removeEventListener('pointermove', onPointer)
      scene.traverse((obj) => {
        const o = obj as THREE.Mesh
        o.geometry?.dispose()
        const m = o.material
        if (Array.isArray(m)) m.forEach((x) => x.dispose())
        else m?.dispose()
      })
      renderer.dispose()
      renderer.forceContextLoss()
      canvas.remove()
    }
  }, [variant])

  return (
    <div ref={wrapRef} className="absolute inset-0 overflow-hidden" aria-hidden="true">
      <div className="pointer-events-none absolute inset-0">
        {labelled.map(({ n }, k) => (
          <div
            key={`${n.kind}-${n.name}`}
            ref={(el) => {
              labelRefs.current[k] = el
            }}
            className="absolute left-0 top-0 flex origin-left items-center gap-1.5 whitespace-nowrap rounded-full border border-white/10 bg-ink-900/55 px-2.5 py-1 text-[11px] font-medium tracking-wide text-white/85 opacity-0 shadow-lg shadow-black/20 transition-opacity duration-300 will-change-transform"
          >
            <span
              className="size-1.5 rounded-full"
              style={{ background: COLORS[n.kind], boxShadow: `0 0 8px ${COLORS[n.kind]}` }}
            />
            {n.name}
            <span className="text-white/45">{n.kind === 'gap' ? 'gap' : 'evidence'}</span>
          </div>
        ))}
      </div>
    </div>
  )
}
