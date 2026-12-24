/** A pure-CSS 3D gyroscope: three glowing rings turning around a soft core. Decorative only. */
export default function Orb({ className = 'size-64' }: { className?: string }) {
  // One "equator" and two "meridians" at ±55°, so the rings read as a sphere from any angle.
  const rings = [
    { t: 'rotateX(78deg)', c: 'rgb(45 212 191 / 0.75)' },
    { t: 'rotateY(55deg)', c: 'rgb(147 125 255 / 0.8)' },
    { t: 'rotateY(-55deg)', c: 'rgb(255 255 255 / 0.35)' },
  ]
  return (
    <div className={`relative [perspective:900px] ${className}`} aria-hidden="true">
      <div className="absolute inset-[30%] rounded-full bg-[radial-gradient(circle,rgb(147_125_255/0.95),rgb(100_64_246/0.35)_45%,transparent_70%)] blur-md" />
      <div className="absolute inset-[42%] rounded-full bg-[radial-gradient(circle,rgb(255_255_255/0.95),rgb(94_234_212/0.6)_50%,transparent_75%)]" />
      <div className="orb-spin absolute inset-0 [transform-style:preserve-3d]">
        {rings.map((r) => (
          <div
            key={r.t}
            className="absolute inset-0 rounded-full"
            style={{
              transform: r.t,
              border: `1.5px solid ${r.c}`,
              boxShadow: `0 0 24px ${r.c}, inset 0 0 24px ${r.c}`,
            }}
          >
            <span
              className="absolute left-1/2 top-0 size-2.5 -translate-x-1/2 -translate-y-1/2 rounded-full bg-white"
              style={{ boxShadow: `0 0 12px 3px ${r.c}` }}
            />
          </div>
        ))}
      </div>
    </div>
  )
}
