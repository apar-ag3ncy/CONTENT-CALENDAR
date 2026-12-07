import { useRef, useState } from 'react'
import { Link, useNavigate, useSearchParams } from 'react-router-dom'
import { ContentForm, type ContentFormValues } from '../components/ContentForm'
import { Reveal } from '../components/Reveal'
import type { ContentItem, ContentType } from '../types/database'
import { useDayItems } from '../hooks/useDayData'
import { useCategories } from '../hooks/useReferenceData'
import { useTeamMembers } from '../hooks/useAdminData'
import { useCreateItem, useUpdateItem } from '../hooks/useMutations'
import { isApiConfigured } from '../lib/api'
import { humanError } from '../lib/errors'
import { useCalendarSectioning } from '../lib/auth'
import { calendarSectionPath, isCalendarSection, sectionsForEntry } from '../lib/calendarSections'
import {
  WEEKDAY_LONG,
  formatLongDate,
  isValidISODate,
  monthKey,
  parseISODate,
  toISODate,
  weekdayMonFirst,
} from '../lib/dates'

/**
 * Dedicated full-page composer for a Post / Reel / Story / Caption — replaces
 * the old popup. Driven by query params: ?date=YYYY-MM-DD with either
 * ?type=post (new) or ?edit=<id> (editing an existing item).
 */
export default function ComposeView() {
  const navigate = useNavigate()
  const [params] = useSearchParams()
  const sectionsEnabled = useCalendarSectioning()

  const dateParam = params.get('date')
  const dateISO = isValidISODate(dateParam ?? undefined)
    ? (dateParam as string)
    : toISODate(new Date())
  const editId = params.get('edit')
  const isEdit = Boolean(editId)
  const requestedType = params.get('type')
  const presetType: ContentType = ['post', 'reel', 'story', 'caption'].includes(requestedType ?? '') ? requestedType as ContentType : 'post'

  const d = parseISODate(dateISO)
  const dayOfWeek = WEEKDAY_LONG[weekdayMonFirst(d)]
  const festivePeriod = params.get('festivePeriod')
  const period = festivePeriod && /^\d{4}(?:-(?:0[1-9]|1[0-2]))?$/.test(festivePeriod) ? festivePeriod : undefined
  const sectionParam = params.get('calendarSection')
  const section = sectionsEnabled && isCalendarSection(sectionParam) ? sectionParam : undefined
  const backTo = section ? calendarSectionPath(section, period)
    : period ? '/festive/' + period
    : `/month/${monthKey(d)}?d=${dateISO}`
  const fromFestivals = backTo.startsWith('/festive/')
  const backLabel = section ? 'Back to calendar' : fromFestivals ? 'Back to Festivals' : 'Back to the day'
  const presetFestival = params.get('festival')?.trim().slice(0, 100)

  const dayItemsQ = useDayItems(dateISO)
  const categoriesQ = useCategories()
  const teamQ = useTeamMembers()
  const createItem = useCreateItem()
  const updateItem = useUpdateItem()

  const [error, setError] = useState<string | null>(null)

  const items = dayItemsQ.data ?? []
  const found = editId ? (items.find((i) => i.id === editId) ?? null) : null
  // Hold on to the item once we've seen it. A background refetch that returns
  // empty (or fails) would otherwise flip `editing` to null mid-edit, unmount
  // ContentForm and throw away everything typed so far — and replace it with
  // "That item couldn't be found" even though the item exists. Reset when the
  // edit target changes.
  const lastEditing = useRef<{ id: string | null; item: typeof found }>({ id: null, item: null })
  if (editId !== lastEditing.current.id) {
    lastEditing.current = { id: editId, item: found }
  } else if (found) {
    lastEditing.current.item = found
  }
  const editing = found ?? lastEditing.current.item

  const saving = createItem.isPending || updateItem.isPending
  // `isResolving` is "no answer from the server yet" — unlike isLoading it
  // doesn't stay true for an empty-but-successful response.
  const loadingEdit = isEdit && !editing && dayItemsQ.isResolving

  function returnToSavedEntry(item: ContentItem) {
    if (!section) { navigate(backTo); return }
    const assigned = sectionsForEntry(item)
    const destination = assigned.includes(section) ? section : assigned[0]
    navigate(calendarSectionPath(destination, period?.length === 4 ? item.date.slice(0, 4) : item.date.slice(0, 7)))
  }

  function handleSubmit(values: ContentFormValues, patch?: Partial<ContentFormValues>) {
    setError(null)
    if (editing) {
      if (patch && Object.keys(patch).length === 0) { navigate(backTo); return }
      updateItem.mutate(
        { id: editing.id, patch: patch ?? values },
        {
          onSuccess: returnToSavedEntry,
          onError: (e) => setError(humanError(e)),
        },
      )
    } else {
      createItem.mutate(values, {
        onSuccess: returnToSavedEntry,
        onError: (e) => setError(humanError(e)),
      })
    }
  }

  return (
    <div className="compose-canvas relative overflow-hidden rounded-[2rem] px-4 py-6 text-white sm:px-7 sm:py-8">
      {/* Decorative oversized watermark */}
      <span aria-hidden className="pointer-events-none absolute -right-6 -top-10 select-none font-serif text-[12rem] leading-none text-white/[0.06] sm:text-[16rem]">
        +
      </span>

      {/* Header */}
      <div className="flex flex-wrap items-center justify-between gap-3">
        <Link
          to={backTo}
          className="inline-flex items-center gap-1.5 rounded-full bg-white/15 px-3.5 py-1.5 text-sm font-semibold text-white ring-1 ring-white/15 backdrop-blur transition hover:bg-white/25"
        >
          <span aria-hidden>←</span> {backLabel}
        </Link>
        <span className="rounded-full bg-white/12 px-3.5 py-1.5 text-xs font-semibold text-white/90 ring-1 ring-white/20 backdrop-blur">
          {formatLongDate(d)}
        </span>
      </div>

      <div className="mt-5">
        <p className="text-[11px] font-bold uppercase tracking-[0.3em] text-flame-200/90">
          {isEdit ? 'Edit content' : 'New content'}
        </p>
        <h1 className="mt-1.5 text-3xl font-extrabold leading-tight tracking-tight text-cream sm:text-[2.6rem]">
          {section ? (isEdit ? 'Edit calendar entry' : 'Add calendar entry') : fromFestivals
            ? (isEdit ? 'Edit festive creative' : 'Add festive creative') : (isEdit ? 'Edit this content' : 'Create something')}
        </h1>
      </div>

      {!isApiConfigured ? (
        <div className="mt-4 rounded-2xl border border-white/25 bg-black/15 px-4 py-2.5 text-sm text-white/90 backdrop-blur">
          ⚠️ The backend isn&rsquo;t connected yet — you can fill this in, but it
          won&rsquo;t save until the PHP API is connected. See the local setup in README.md.
        </div>
      ) : null}

      <Reveal>
        <div className="mt-6">
          {loadingEdit ? (
            <div className="pin-card py-10 text-center text-sm text-slate-400">Loading…</div>
          ) : isEdit && !editing && !dayItemsQ.isResolving ? (
            <div className="pin-card py-10 text-center">
              <p className="text-sm text-slate-500">That item couldn&rsquo;t be found.</p>
              <Link to={backTo} className="mt-3 inline-block text-sm font-semibold text-brand-700 hover:underline dark:text-brand-300">
                ← {backLabel}
              </Link>
            </div>
          ) : (
            <ContentForm
              key={`${dateISO}:${editId ?? presetType}`}
              dateISO={dateISO}
              dayOfWeek={dayOfWeek}
              existing={editing}
              presetType={isEdit ? undefined : presetType}
              presetFestival={isEdit ? undefined : presetFestival}
              sectionsEnabled={sectionsEnabled}
              presetSection={section}
              categories={categoriesQ.data ?? []}
              teamMembers={teamQ.data ?? []}
              saving={saving}
              errorMessage={error}
              onSubmit={handleSubmit}
              onCancel={() => navigate(backTo)}
            />
          )}
        </div>
      </Reveal>
    </div>
  )
}
