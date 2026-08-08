/**
 * Primitivas de UI compartidas.
 *
 * Existen para que las clases de Tailwind que definen "cómo es un panel" o
 * "cómo es un botón" estén en un solo sitio: repetidas por los componentes,
 * cualquier ajuste de estilo obligaría a un buscar-y-reemplazar.
 */

export function Panel({ title, hint, children, actions }) {
  return (
    <section className="rounded-xl border border-[--color-line] bg-[--color-surface-raised] p-5 shadow-sm">
      {(title || actions) && (
        <header className="mb-4 flex items-start justify-between gap-4">
          <div>
            {title && <h2 className="text-base font-semibold">{title}</h2>}
            {hint && <p className="mt-1 text-sm text-[--color-ink-soft]">{hint}</p>}
          </div>
          {actions}
        </header>
      )}
      {children}
    </section>
  );
}

const BUTTON_VARIANTS = {
  primary:
    "bg-[--color-accent] text-white hover:brightness-110 disabled:hover:brightness-100",
  secondary:
    "border border-[--color-line] bg-[--color-surface] hover:bg-[--color-accent-soft]",
  ghost: "text-[--color-ink-soft] hover:bg-[--color-accent-soft] hover:text-[--color-ink]",
};

export function Button({ variant = "secondary", className = "", ...props }) {
  return (
    <button
      className={`inline-flex items-center justify-center gap-2 rounded-lg px-3.5 py-2 text-sm
        font-medium transition disabled:cursor-not-allowed disabled:opacity-50
        focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-[--color-accent]
        ${BUTTON_VARIANTS[variant]} ${className}`}
      {...props}
    />
  );
}

export function TextInput({ className = "", ...props }) {
  return (
    <input
      className={`w-full rounded-lg border border-[--color-line] bg-[--color-surface] px-3 py-2
        text-sm placeholder:text-[--color-ink-soft]
        focus:border-[--color-accent] focus:outline-none focus:ring-2 focus:ring-[--color-accent]/30
        ${className}`}
      {...props}
    />
  );
}

const NOTE_TONES = {
  warn: "border-amber-500/40 bg-amber-500/10 text-amber-900 dark:text-amber-200",
  error: "border-red-500/40 bg-red-500/10 text-red-900 dark:text-red-200",
  info: "border-[--color-line] bg-[--color-accent-soft]",
};

export function Note({ tone = "info", children }) {
  if (!children) return null;

  return (
    <p className={`rounded-lg border px-3 py-2 text-sm ${NOTE_TONES[tone]}`}>{children}</p>
  );
}

const STATUS_TONES = {
  queued: "bg-slate-500/15 text-slate-600 dark:text-slate-300",
  running: "bg-blue-500/15 text-blue-700 dark:text-blue-300",
  success: "bg-emerald-500/15 text-emerald-700 dark:text-emerald-300",
  failed: "bg-red-500/15 text-red-700 dark:text-red-300",
  cancelled: "bg-slate-500/15 text-slate-600 dark:text-slate-300",
};

export function StatusBadge({ status }) {
  return (
    <span
      className={`inline-block rounded-full px-2.5 py-0.5 text-xs font-medium
        ${STATUS_TONES[status] || STATUS_TONES.queued}`}
    >
      {status}
    </span>
  );
}
