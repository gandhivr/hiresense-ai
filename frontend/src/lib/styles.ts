/** Shared Tailwind class strings for buttons and button-like links. */
const base =
  'inline-flex items-center justify-center gap-2 whitespace-nowrap rounded-xl px-4 py-2.5 text-sm font-semibold transition duration-300 ease-out-expo disabled:pointer-events-none disabled:opacity-50'

export const btn = {
  primary: `${base} bg-linear-to-b from-brand-500 to-brand-700 text-white shadow-[0_10px_24px_-10px_rgb(100_64_246/0.75),inset_0_1px_0_rgb(255_255_255/0.22)] hover:-translate-y-0.5 hover:shadow-[0_16px_30px_-12px_rgb(100_64_246/0.85),inset_0_1px_0_rgb(255_255_255/0.3)] active:translate-y-0`,
  secondary: `${base} border border-slate-200 bg-white text-slate-700 shadow-sm hover:-translate-y-0.5 hover:border-slate-300 hover:text-slate-900 active:translate-y-0`,
  danger: `${base} border border-red-200 bg-white text-red-700 hover:bg-red-50`,
  /** The final, irreversible step (deleting an account). */
  dangerSolid: `${base} bg-red-600 text-white shadow-sm hover:bg-red-700`,
  /** Bright pill on dark backgrounds (landing, auth panel). */
  glow: `${base} rounded-full bg-white px-6 py-3 text-ink-950 shadow-[0_0_0_1px_rgb(255_255_255/0.4),0_12px_40px_-8px_rgb(147_125_255/0.65)] hover:-translate-y-0.5 hover:shadow-[0_0_0_1px_rgb(255_255_255/0.6),0_18px_50px_-8px_rgb(45_212_191/0.6)] active:translate-y-0`,
  /** Outline pill on dark backgrounds. */
  ghostDark: `${base} rounded-full border border-white/15 bg-white/5 px-6 py-3 text-white backdrop-blur hover:border-white/30 hover:bg-white/10`,
  link: 'text-sm font-semibold text-brand-600 underline-offset-4 hover:text-brand-700 hover:underline',
}

/** Card surface used across the signed-in app. */
export const card = 'rounded-2xl border border-slate-200/80 bg-white/90 shadow-[0_1px_2px_rgb(15_23_42/0.04),0_8px_24px_-12px_rgb(15_23_42/0.08)]'

/** Text inputs, selects and textareas. */
export const input =
  'w-full rounded-xl border border-slate-200 bg-white px-3.5 py-2.5 text-sm text-slate-900 shadow-sm transition placeholder:text-slate-400 focus:border-brand-400 focus:outline-none focus:ring-4 focus:ring-brand-500/15 aria-invalid:border-red-400 aria-invalid:focus:ring-red-500/15'
