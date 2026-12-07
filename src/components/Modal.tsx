import { useEffect, useRef, type ReactNode } from 'react'
import { useDialog } from '../hooks/useDialog'

export function Modal({
  open,
  onClose,
  title,
  subtitle,
  accent,
  icon,
  children,
  wide = false,
  className = '',
  footer,
  closeDisabled = false,
}: {
  open: boolean
  onClose: () => void
  title: string
  subtitle?: string
  accent?: boolean
  icon?: ReactNode
  wide?: boolean
  className?: string
  footer?: ReactNode
  closeDisabled?: boolean
  children: ReactNode
}) {
  const panelRef = useDialog(open, onClose)
  const viewportRef = useRef<HTMLDivElement>(null)
  // Hold onClose in a ref so the close handlers below stay stable.
  const onCloseRef = useRef(onClose)
  onCloseRef.current = onClose

  useEffect(() => {
    if (!open) return
    const viewport = window.visualViewport
    let frame = 0
    // Mobile keyboards shrink the visual viewport, not always the layout
    // viewport. Keep the footer in reach without disabling pinch-to-zoom.
    const resize = () => {
      if (viewport && viewport.scale !== 1) return
      viewportRef.current?.style.setProperty('--dialog-viewport-height', `${viewport?.height ?? window.innerHeight}px`)
      viewportRef.current?.style.setProperty('--dialog-viewport-top', `${viewport?.offsetTop ?? 0}px`)
      cancelAnimationFrame(frame)
      frame = requestAnimationFrame(() => {
        const body = viewportRef.current?.querySelector('.dialog-body')
        const field = document.activeElement
        if (!body || !(field instanceof HTMLElement) || !body.contains(field) || !field.matches('input, textarea, select')) return
        const bounds = body.getBoundingClientRect()
        const target = field.getBoundingClientRect()
        // Keyboard/rotation can hide a field that was already focused. Scroll
        // only the form body, keeping the page and footer in place.
        const above = target.top - bounds.top - 12
        const below = target.bottom - bounds.bottom + 12
        if (above < 0) body.scrollBy({ top: above, behavior: 'instant' })
        else if (below > 0) body.scrollBy({ top: Math.min(below, above), behavior: 'instant' })
      })
    }
    resize()
    viewport?.addEventListener('resize', resize)
    viewport?.addEventListener('scroll', resize)
    window.addEventListener('resize', resize)
    return () => {
      cancelAnimationFrame(frame)
      viewport?.removeEventListener('resize', resize)
      viewport?.removeEventListener('scroll', resize)
      window.removeEventListener('resize', resize)
    }
  }, [open])

  if (!open) return null

  return (
    <div
      ref={viewportRef}
      className="dialog-viewport fixed inset-0 z-50 flex items-end justify-center sm:items-center"
      role="dialog"
      aria-modal="true"
      aria-label={title}
    >
      <div
        className="absolute inset-0 bg-slate-900/40"
        onClick={() => onCloseRef.current()}
        aria-hidden
      />
      <div
        ref={panelRef}
        tabIndex={-1}
        className={`app-dialog relative z-10 flex max-h-[92vh] w-full ${wide ? 'max-w-2xl' : 'max-w-lg'} flex-col overflow-hidden rounded-t-2xl bg-white shadow-xl outline-none sm:rounded-2xl ${className}`}
      >
        {accent ? (
          <div className="h-1 w-full flex-none bg-brand-600" aria-hidden />
        ) : null}
        <div
          className={`dialog-header flex flex-none items-start justify-between gap-3 border-b px-5 ${
            accent
              ? 'border-brand-100 bg-gradient-to-b from-brand-50/70 to-white pb-4 pt-4'
              : 'border-slate-100 py-3'
          }`}
        >
          <div className="flex min-w-0 items-center gap-3">
            {icon ? (
              <span className="grid h-10 w-10 flex-none place-items-center rounded-xl bg-brand-600 text-white shadow-[0_6px_16px_-6px_rgba(214,46,20,0.6)]">
                {icon}
              </span>
            ) : null}
            <div className="min-w-0">
              <h2 className="text-[17px] font-bold leading-tight tracking-tight text-slate-900">
                {title}
              </h2>
              {subtitle ? (
                <p className="mt-0.5 text-xs font-medium text-slate-500">
                  {subtitle}
                </p>
              ) : null}
            </div>
          </div>
          <button
            type="button"
            disabled={closeDisabled}
            onClick={() => onCloseRef.current()}
            aria-label="Close"
            className="dialog-close grid h-11 w-11 flex-none place-items-center rounded-lg transition"
          >
            <svg
              viewBox="0 0 24 24"
              fill="none"
              stroke="currentColor"
              strokeWidth={1.8}
              strokeLinecap="round"
              strokeLinejoin="round"
              className="h-5 w-5"
            >
              <path d="M6 6l12 12M18 6 6 18" />
            </svg>
          </button>
        </div>
        <div className="dialog-body min-h-0 overflow-y-auto px-5 py-4">{children}</div>
        {footer ? <div className="dialog-footer flex-none">{footer}</div> : null}
      </div>
    </div>
  )
}
