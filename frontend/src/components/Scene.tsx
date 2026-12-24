import { lazy, Suspense } from 'react'
import type { ConstellationProps } from '../three/SkillConstellation'

// three.js lives in its own chunk, fetched only by pages that show the scene.
const SkillConstellation = lazy(() => import('../three/SkillConstellation'))

export default function Scene(props: ConstellationProps) {
  return (
    <Suspense fallback={null}>
      <SkillConstellation {...props} />
    </Suspense>
  )
}
