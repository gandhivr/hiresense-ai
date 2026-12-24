import { useEffect, useState } from 'react'

/** Counts from 0 up to `target` with an ease-out curve. Instant for reduced-motion users. */
export function useCountUp(target: number | undefined, duration = 1100) {
  const [value, setValue] = useState(0)

  useEffect(() => {
    if (target === undefined) return
    const still = window.matchMedia?.('(prefers-reduced-motion: reduce)').matches
    const total = still ? 0 : duration
    const start = performance.now()
    let raf = 0
    const tick = (now: number) => {
      const p = total === 0 ? 1 : Math.min(1, (now - start) / total)
      setValue(Math.round(target * (1 - Math.pow(1 - p, 3))))
      if (p < 1) raf = requestAnimationFrame(tick)
    }
    raf = requestAnimationFrame(tick)
    return () => cancelAnimationFrame(raf)
  }, [target, duration])

  return target === undefined ? undefined : value
}
