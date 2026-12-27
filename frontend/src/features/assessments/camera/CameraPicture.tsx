import { useEffect, useRef } from 'react'

/** What the camera sees, mirrored as people expect. Shown to the candidate only. */
export default function CameraPicture({ stream, className = '' }: { stream: MediaStream | null; className?: string }) {
  const video = useRef<HTMLVideoElement>(null)
  useEffect(() => {
    const el = video.current
    if (!el) return
    el.srcObject = stream
    if (stream) void el.play()?.catch(() => {})
    return () => {
      el.srcObject = null
    }
  }, [stream])

  return (
    <video
      ref={video}
      muted
      playsInline
      disablePictureInPicture
      aria-label="Your camera picture"
      className={`aspect-4/3 w-full -scale-x-100 rounded-2xl bg-ink-950 object-cover ${className}`}
    />
  )
}
