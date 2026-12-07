import { useId, useState, type FormEvent } from 'react'
import { Link, Navigate, useNavigate, useParams } from 'react-router-dom'
import { useMutation, useQueryClient } from '@tanstack/react-query'
import { Modal } from '../components/Modal'
import { UiIcon } from '../components/UiIcon'
import { useContentItems, useSpecialDays } from '../hooks/useCalendarData'
import { req } from '../lib/api'
import { useActiveWorkspaceName, useCalendarSectioning, useCanEdit } from '../lib/auth'
import { groupByDate } from '../lib/calendar'
import { CALENDAR_SECTIONS, CALENDAR_SECTION_LABELS, calendarSectionPath, sectionsForEntry } from '../lib/calendarSections'
import { CONTENT_TYPE_META } from '../lib/contentMeta'
import { formatMonthYear, parseISODate, parseMonthKey, toISODate } from '../lib/dates'
import { festivalCalendar, hasMovableDates, storageLink } from '../lib/festivals'
import type { CalendarSection, ContentItem, MediaItem, SpecialDay } from '../types/database'
import './FestiveView.css'

const months = Array.from({ length: 12 }, (_, i) => String(i + 1).padStart(2, '0'))
const monthLabel = (month: string) => parseISODate(`2026-${month}-01`).toLocaleDateString('en-IN', { month: 'long' })
const dateLabel = (date: string) => parseISODate(date).toLocaleDateString('en-IN', { day: 'numeric', month: 'short' })
const isVideo = (file: MediaItem) => /\.(mp4|mov|webm|m4v)$/i.test(file.name) || /\.(mp4|mov|webm|m4v)$/i.test(file.url)

function calendarEntryGroups(entries: ContentItem[], groupByFestival: boolean) {
  if (!groupByFestival) return Array.from(groupByDate(entries), ([date, creatives]) => ({ date, key: date, name: '', creatives }))
  const groups = new Map<string, { date: string; key: string; name: string; creatives: ContentItem[] }>()
  for (const item of entries) {
    const name = item.festival_name?.trim() || 'Festive creatives'
    const key = `${item.date}:${name}`
    const group = groups.get(key)
    if (group) group.creatives.push(item)
    else groups.set(key, { key, date: item.date, name, creatives: [item] })
  }
  return Array.from(groups.values())
}

function entryUrl(date: string, period: string, section?: CalendarSection, extra?: { festival: string } | { edit: string }) {
  const params = new URLSearchParams({ date, festivePeriod: period, ...extra })
  if (section) params.set('calendarSection', section)
  return '/compose?' + params
}

function DownloadCreative({ file }: { file: MediaItem }) {
  return <a className="festive-action" href={file.url} download={file.name} target="_blank" rel="noopener" aria-label={`Download ${file.name}`}>Download</a>
}

function SharedFiles({ url }: { url: URL }) {
  const isDrive = ['drive.google.com', 'docs.google.com'].includes(url.hostname)
  return <a className="festive-action" href={url.href} target="_blank" rel="noopener noreferrer" aria-label={isDrive ? 'Open in Google Drive' : 'Open shared files'}>
    <UiIcon name="arrow" size={16} />{isDrive ? 'Google Drive' : 'Shared files'}
  </a>
}

function CreativeCard({ item, section, onOpen }: { item: ContentItem; section?: CalendarSection; onOpen: () => void }) {
  const cover = item.media.find(file => file.thumb || !isVideo(file)) ?? item.media[0]
  const source = cover?.thumb || (cover && !isVideo(cover) ? cover.url : undefined)
  const [failed, setFailed] = useState<string>()
  const kind = CONTENT_TYPE_META[item.type]?.label ?? 'Creative'
  const cloud = storageLink(item.drive_link)
  const hasFiles = item.media.length > 0 || cloud
  const other = section && sectionsForEntry(item).find(value => value !== section)
  return (
    <div className="festive-creative">
      <button type="button" className={`festive-preview${section && !cover ? ' festive-preview-text' : ''}`} aria-label={`Preview ${item.title || kind}`} onClick={onOpen}>
        {(cover || !section) && <span className="festive-cover">
          {source && failed !== source ? <img src={source} alt="" loading="lazy" decoding="async" onError={() => setFailed(source)} />
            : <UiIcon name={cover && isVideo(cover) ? 'campaign' : 'layers'} size={24} />}
          {cover && isVideo(cover) && <span className="festive-kind">Reel</span>}
        </span>}
        <span className="festive-title">{item.title || kind}
          {other && <span className="festive-shared-label">Also in {CALENDAR_SECTION_LABELS[other]}</span>}
        </span>
      </button>
      {hasFiles && <div className="festive-card-actions">
        {item.media.length === 1 && <DownloadCreative file={item.media[0]} />}
        {item.media.length > 1 && <button type="button" className="festive-action" onClick={onOpen}>View {item.media.length} files</button>}
        {cloud && <SharedFiles url={cloud} />}
      </div>}
    </div>
  )
}

function CreativeDetails({ item, period, section, canEdit, onClose }: {
  item: ContentItem; period: string; section?: CalendarSection; canEdit: boolean; onClose: () => void
}) {
  const [activeIndex, setActiveIndex] = useState(0)
  const selectedIndex = activeIndex < item.media.length ? activeIndex : 0
  const file = item.media[selectedIndex]
  const cloud = storageLink(item.drive_link)
  return (
    <Modal open title={item.title || 'Calendar entry'} subtitle={section ? dateLabel(item.date) : item.festival_name ?? undefined} onClose={onClose} className="festive-dialog"
      footer={(file || cloud) && <div className="festive-dialog-actions">
        {file && <DownloadCreative file={file} />}
        {cloud && <SharedFiles url={cloud} />}
      </div>}>
      <div className="festive-details">
        {item.media.length > 1 && <label className="festive-control festive-file-picker">
          Preview file
          <select value={selectedIndex} onChange={event => setActiveIndex(Number(event.target.value))}>
            {item.media.map((media, index) => <option key={`${media.path}:${index}`} value={index}>{media.name}</option>)}
          </select>
        </label>}
        {file && <div className="festive-full-preview">
          {isVideo(file) ? <video key={file.url} src={file.url} poster={file.thumb} controls playsInline preload="none" />
            : <img src={file.url} alt={item.media.length > 1 ? file.name : item.title || file.name} decoding="async" />}
        </div>}
        {item.caption && <p className="festive-caption">{item.caption}</p>}
        {!file && !cloud && !item.caption && <p className="festive-muted">No files have been attached.</p>}
        {canEdit && <Link className="festive-action" to={entryUrl(item.date, period, section, { edit: item.id })}>{section ? 'Edit entry' : 'Edit creative'}</Link>}
      </div>
    </Modal>
  )
}

function AddFestival({ year, month, onClose, onSaved }: { year: number; month: string; onClose: () => void; onSaved: (festival: SpecialDay) => void }) {
  const cache = useQueryClient()
  const formId = useId()
  const create = useMutation({
    mutationFn: ({ date, label }: { date: string; label: string }) => req<SpecialDay>('/api/special-days', {
      method: 'POST',
      body: JSON.stringify({ date, label }),
    }),
    onSuccess: async festival => {
      await cache.invalidateQueries({ queryKey: ['special_days'] })
      onSaved(festival)
    },
  })
  function save(event: FormEvent<HTMLFormElement>) {
    event.preventDefault()
    const values = new FormData(event.currentTarget)
    const date = String(values.get('date'))
    const label = String(values.get('label')).trim()
    if (!label || create.isPending) return
    create.mutate({ date, label })
  }
  return (
    <Modal open title="Add festival" onClose={onClose} className="festive-dialog"
      footer={<div className="festive-dialog-actions">
        <button className="btn-primary min-h-11" form={formId} type="submit" disabled={create.isPending}>{create.isPending ? 'Saving…' : 'Save festival'}</button>
      </div>}>
      <form id={formId} className="festive-add-form" onSubmit={save}>
        <label>Festival name<input name="label" required maxLength={100} /></label>
        <label>Date<input name="date" type="date" required min={`${year}-01-01`} max={`${year}-12-31`} defaultValue={`${year}-${month || '01'}-01`} /></label>
        {create.isError && <p role="alert">{create.error.message}</p>}
      </form>
    </Modal>
  )
}

export default function FestiveView({ section = 'festive' }: { section?: CalendarSection }) {
  const { month: period } = useParams()
  const navigate = useNavigate()
  const now = new Date()
  const parsedMonth = parseMonthKey(period)
  const parsed = parsedMonth && parsedMonth.year >= 1900 ? parsedMonth : null
  const wholeYear = /^\d{4}$/.test(period ?? '') && Number(period) >= 1900
  const year = parsed?.year ?? (wholeYear ? Number(period) : now.getFullYear())
  const month = parsed ? months[parsed.month0] : ''
  const items = useContentItems(`${year}-01-01`, `${year}-12-31`)
  const isFestive = section === 'festive'
  const special = useSpecialDays(`${year}-01-01`, `${year}-12-31`, isFestive)
  const workspace = useActiveWorkspaceName()
  const sectionsEnabled = useCalendarSectioning()
  const activeSection = sectionsEnabled ? section : undefined
  const canEdit = useCanEdit()
  const [showDates, setShowDates] = useState(false)
  const [search, setSearch] = useState('')
  const [openId, setOpenId] = useState<string>()
  const [adding, setAdding] = useState(false)
  if (!isFestive && !sectionsEnabled) return <Navigate to="/grid" replace />
  if (!period || (!parsed && !wholeYear)) return <Navigate to={calendarSectionPath(section, String(year))} replace />

  const term = search.trim().toLowerCase()
  const sectionItems = (items.data ?? []).filter(item => sectionsForEntry(item).includes(section))
  const groups = isFestive && (!sectionsEnabled || showDates)
    ? festivalCalendar(year, special.data ?? [], sectionItems)
    : calendarEntryGroups(sectionItems, isFestive)
  const visibleGroups = groups
    .filter(group => !month || group.date.slice(5, 7) === month)
    .flatMap(group => {
      const matchesGroup = group.name.toLowerCase().includes(term)
      const creatives = group.creatives.filter(item => {
        const hasFiles = item.media.length > 0 || storageLink(item.drive_link)
        const matchesSearch = matchesGroup || item.title?.toLowerCase().includes(term) || item.festival_name?.toLowerCase().includes(term)
          || item.media.some(file => file.name.toLowerCase().includes(term))
        return (sectionsEnabled || showDates || hasFiles) && matchesSearch
      })
      return creatives.length || (isFestive && showDates && matchesGroup) ? [{ ...group, creatives }] : []
    })
  const byMonth = new Map<string, typeof visibleGroups>()
  for (const entry of visibleGroups) {
    const key = entry.date.slice(5, 7)
    const group = byMonth.get(key)
    if (group) group.push(entry)
    else byMonth.set(key, [entry])
  }
  const activeItem = sectionItems.find(item => item.id === openId)
  const toPeriod = (nextYear: number, nextMonth = month) => calendarSectionPath(section, `${nextYear}${nextMonth ? '-' + nextMonth : ''}`)
  const today = toISODate(now)
  const defaultDate = today.startsWith(period) ? today : `${year}-${month || '01'}-01`
  const loadError = items.isError || special.isError
  const loading = items.isLoading || special.isLoading
  return (
    <div className="festive-library">
      <header className="festive-header">
        <div>
          <h1>{sectionsEnabled ? CALENDAR_SECTION_LABELS[section] : 'Festivals'}</h1>
          {workspace && <p className="festive-muted">{workspace}</p>}
        </div>
        {canEdit && <div className="festive-header-actions">
          {sectionsEnabled && <Link className="btn-primary min-h-11" to={entryUrl(defaultDate, period, activeSection)}><UiIcon name="plus" />Add entry</Link>}
          {isFestive && (!sectionsEnabled || showDates) && <button type="button" className={sectionsEnabled ? 'festive-action' : 'btn-primary min-h-11'} onClick={() => setAdding(true)}>
            <UiIcon name="plus" />Add festival
          </button>}
        </div>}
      </header>

      <div className="card festive-filters">
        {sectionsEnabled && <nav className="calendar-sections-nav" aria-label="Calendar sections">
          {CALENDAR_SECTIONS.map(value => <Link key={value} to={calendarSectionPath(value, period)} aria-current={value === section ? 'page' : undefined}>
            {CALENDAR_SECTION_LABELS[value]}
          </Link>)}
        </nav>}
        {isFestive && <div className="festive-mode" role="group" aria-label="Festival view">
          <button type="button" aria-pressed={!showDates} onClick={() => setShowDates(false)}>{sectionsEnabled ? 'Entries' : 'Creatives'}</button>
          <button type="button" aria-pressed={showDates} onClick={() => setShowDates(true)}>Festival dates</button>
        </div>}
        <div className="festive-controls">
          <nav className="festive-year" aria-label={sectionsEnabled ? 'Calendar year' : 'Festival year'}>
            {year > 1900 && <Link className="festive-action" to={toPeriod(year - 1)} aria-label="Previous year"><UiIcon name="chevron-left" /></Link>}
            <strong>{year}</strong>
            {year < 9999 && <Link className="festive-action" to={toPeriod(year + 1)} aria-label="Next year"><UiIcon name="chevron-right" /></Link>}
          </nav>
          <label className="festive-control"><span className="sr-only">{sectionsEnabled ? 'Calendar month' : 'Festival month'}</span>
            <select value={month} onChange={e => navigate(toPeriod(year, e.target.value))}>
              <option value="">All months</option>
              {months.map(value => <option key={value} value={value}>{monthLabel(value)}</option>)}
            </select>
          </label>
          <label className="festive-control festive-search"><span className="sr-only">{isFestive ? 'Search festivals, creatives, or filenames' : 'Search entries or filenames'}</span>
            <input type="search" value={search} placeholder={showDates ? 'Search festival dates…' : sectionsEnabled ? 'Search entries…' : 'Search creatives…'} onChange={e => setSearch(e.target.value)} />
          </label>
        </div>
      </div>

      {loading && <p role="status" className="card">Loading {sectionsEnabled ? 'calendar' : 'festival library'}…</p>}
      {loadError && <div role="alert" className="card festive-error">
        Some {isFestive ? 'festival' : 'calendar'} data could not be loaded.
        <button className="festive-action" type="button" onClick={() => { void items.refetch(); if (isFestive) void special.refetch() }}>Try again</button>
      </div>}
      {showDates && !hasMovableDates(year) && <p className="festive-muted">This year shows fixed holidays and dates added in this workspace. Movable festival dates are available for 2026 and 2027.</p>}

      {!loading && Array.from(byMonth, ([value, festivalRows]) => <section key={value} className="card festive-month">
          <h2>{formatMonthYear(year, Number(value) - 1)}</h2>
          {festivalRows.map(festival => <article className="festive-occasion" key={festival.key}>
            <div className="festive-occasion-head">
              <div>{festival.name ? <><time dateTime={festival.date}>{dateLabel(festival.date)}</time><h3>{festival.name}</h3></>
                : <h3><time dateTime={festival.date} className="calendar-group-date">{dateLabel(festival.date)}</time></h3>}</div>
              {canEdit && isFestive && festival.name && <Link className="festive-action" to={entryUrl(festival.date, period, activeSection, { festival: festival.name })}>Add creative<span className="sr-only"> for {festival.name}</span></Link>}
            </div>
            {festival.creatives.length > 0 && <div className={`festive-grid${sectionsEnabled && isFestive ? ' festive-artwork-grid' : ''}`}>
              {festival.creatives.map(item => <CreativeCard key={item.id} item={item} section={activeSection} onOpen={() => setOpenId(item.id)} />)}
            </div>}
          </article>)}
        </section>)}
      {!loading && !loadError && !byMonth.size && <div className="card festive-empty">
        <p>{term ? 'No matching results.' : showDates ? 'No festival dates for this period.'
          : sectionsEnabled ? 'No entries in this section for this period.' : 'No creatives with files or shared links for this period.'}</p>
        <div className="festive-card-actions">
          {term && <button type="button" className="festive-action" onClick={() => setSearch('')}>Clear search</button>}
          {month && <Link className="festive-action" to={toPeriod(year, '')}>View all months</Link>}
          {isFestive && !showDates && <button type="button" className="festive-action" onClick={() => setShowDates(true)}>Show festival dates</button>}
        </div>
      </div>}
      {activeItem && <CreativeDetails key={activeItem.id} item={activeItem} period={period} section={activeSection} canEdit={canEdit} onClose={() => setOpenId(undefined)} />}
      {adding && canEdit && <AddFestival key={year} year={year} month={month} onClose={() => setAdding(false)} onSaved={festival => {
        const savedMonth = festival.date.slice(5, 7)
        setAdding(false)
        setShowDates(true)
        setSearch('')
        if (month && month !== savedMonth) navigate(toPeriod(year, savedMonth))
      }} />}
    </div>
  )
}
