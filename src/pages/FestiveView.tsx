import { useState, type FormEvent } from 'react'
import { Link, Navigate, useNavigate, useParams } from 'react-router-dom'
import { useMutation, useQueryClient } from '@tanstack/react-query'
import { Modal } from '../components/Modal'
import { UiIcon } from '../components/UiIcon'
import { useContentItems, useSpecialDays } from '../hooks/useCalendarData'
import { req } from '../lib/api'
import { useActiveWorkspaceName, useCanEdit } from '../lib/auth'
import { CONTENT_TYPE_META } from '../lib/contentMeta'
import { formatMonthYear, monthKey, parseISODate, parseMonthKey } from '../lib/dates'
import { festivalCalendar, hasMovableDates, storageLink } from '../lib/festivals'
import type { ContentItem, MediaItem, SpecialDay } from '../types/database'
import './FestiveView.css'

const months = Array.from({ length: 12 }, (_, i) => String(i + 1).padStart(2, '0'))
const monthLabel = (month: string) => parseISODate(`2026-${month}-01`).toLocaleDateString('en-IN', { month: 'long' })
const dateLabel = (date: string) => parseISODate(date).toLocaleDateString('en-IN', { day: 'numeric', month: 'short' })
const isVideo = (file: MediaItem) => /\.(mp4|mov|webm|m4v)$/i.test(file.name) || /\.(mp4|mov|webm|m4v)$/i.test(file.url)

function creativeUrl(item: { date: string; name: string }, period: string) {
  return '/compose?' + new URLSearchParams({ date: item.date, festival: item.name, festivePeriod: period })
}

function CreativeCard({ item, onOpen }: { item: ContentItem; onOpen: () => void }) {
  const cover = item.media.find(file => file.thumb || !isVideo(file)) ?? item.media[0]
  const source = cover?.thumb || (cover && !isVideo(cover) ? cover.url : undefined)
  const [failed, setFailed] = useState<string>()
  const kind = CONTENT_TYPE_META[item.type]?.label ?? 'Creative'
  return (
    <button type="button" className="festive-creative" onClick={onOpen}>
      <span className="festive-cover">
        {source && failed !== source ? <img src={source} alt="" loading="lazy" decoding="async" onError={() => setFailed(source)} />
          : <UiIcon name={cover && isVideo(cover) ? 'campaign' : 'layers'} size={28} />}
        <span className="festive-kind">{kind}</span>
      </span>
      <span className="festive-title">{item.title || kind}</span>
      <span className="festive-meta">{item.media.length ? `${item.media.length} ${item.media.length === 1 ? 'file' : 'files'}` : storageLink(item.drive_link) ? 'Shared link' : 'View details'}</span>
    </button>
  )
}

function CreativeDetails({ item, period, canEdit, onClose }: { item: ContentItem; period: string; canEdit: boolean; onClose: () => void }) {
  const [activeIndex, setActiveIndex] = useState(0)
  const file = item.media[activeIndex] ?? item.media[0]
  const cloud = storageLink(item.drive_link)
  const isDrive = cloud && ['drive.google.com', 'docs.google.com'].includes(cloud.hostname)
  return (
    <Modal open title={item.title || 'Festive creative'} subtitle={item.festival_name ?? undefined} onClose={onClose}>
      <div className="festive-details">
        {file && <div className="festive-full-preview">
          {isVideo(file) ? <video key={file.url} src={file.url} poster={file.thumb} controls playsInline preload="none" />
            : <img src={file.url} alt={item.title || file.name} decoding="async" />}
        </div>}
        {item.caption && <p className="festive-caption">{item.caption}</p>}
        {item.media.length > 0 && <ul className="festive-files" aria-label="Creative files">
          {item.media.map((media, index) => <li key={`${media.path}:${index}`}>
            {item.media.length > 1 ? <button type="button" aria-pressed={index === activeIndex} onClick={() => setActiveIndex(index)}>{media.name}</button> : <span>{media.name}</span>}
            <a className="festive-action" href={media.url} download={media.name} target="_blank" rel="noopener" aria-label={`Download ${media.name}`}>Download</a>
          </li>)}
        </ul>}
        {cloud && <a className="festive-action" href={cloud.href} target="_blank" rel="noopener noreferrer"><UiIcon name="arrow" size={16} />{isDrive ? 'Open in Google Drive' : 'Open shared files'}</a>}
        {!file && !cloud && <p className="festive-muted">No files have been attached.</p>}
        {canEdit && <Link className="festive-action" to={'/compose?' + new URLSearchParams({ date: item.date, edit: item.id, festivePeriod: period })}>Edit creative</Link>}
      </div>
    </Modal>
  )
}

function AddFestival({ year, month, onClose }: { year: number; month: string; onClose: () => void }) {
  const cache = useQueryClient()
  const create = useMutation({
    mutationFn: ({ date, label }: { date: string; label: string }) => req<SpecialDay>('/api/special-days', {
      method: 'POST',
      body: JSON.stringify({ date, label }),
    }),
    onSuccess: async () => {
      await cache.invalidateQueries({ queryKey: ['special_days'] })
      onClose()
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
    <Modal open title="Add festival" onClose={onClose}>
      <form className="festive-add-form" onSubmit={save}>
        <label>Festival name<input name="label" required maxLength={100} /></label>
        <label>Date<input name="date" type="date" required min={`${year}-01-01`} max={`${year}-12-31`} defaultValue={`${year}-${month || '01'}-01`} /></label>
        {create.isError && <p role="alert">{create.error.message}</p>}
        <button className="btn-primary min-h-11" type="submit" disabled={create.isPending}>{create.isPending ? 'Saving…' : 'Save festival'}</button>
      </form>
    </Modal>
  )
}

export default function FestiveView() {
  const { month: period } = useParams()
  const navigate = useNavigate()
  const now = new Date()
  const parsedMonth = parseMonthKey(period)
  const parsed = parsedMonth && parsedMonth.year >= 1900 ? parsedMonth : null
  const wholeYear = /^\d{4}$/.test(period ?? '') && Number(period) >= 1900
  const year = parsed?.year ?? (wholeYear ? Number(period) : now.getFullYear())
  const month = parsed ? months[parsed.month0] : ''
  const items = useContentItems(`${year}-01-01`, `${year}-12-31`)
  const special = useSpecialDays(`${year}-01-01`, `${year}-12-31`)
  const workspace = useActiveWorkspaceName()
  const canEdit = useCanEdit()
  const [search, setSearch] = useState('')
  const [openId, setOpenId] = useState<string>()
  const [adding, setAdding] = useState(false)
  if (!parsed && !wholeYear) return <Navigate to={`/festive/${monthKey(now)}`} replace />

  const festivals = festivalCalendar(year, special.data ?? [], items.data ?? [])
  const term = search.trim().toLowerCase()
  const selectedMonths = month ? [month] : months
  const activeItem = items.data?.find(item => item.id === openId && item.is_festive)
  const toPeriod = (nextYear: number, nextMonth = month) => `/festive/${nextYear}${nextMonth ? '-' + nextMonth : ''}`
  const loadError = items.isError || special.isError
  const loading = items.isLoading || special.isLoading
  return (
    <div className="festive-library">
      <header className="card festive-header">
        <div>
          {workspace && <p className="festive-muted">{workspace}</p>}
          <h1>Festivals</h1>
          <p className="festive-muted">Browse festival dates, preview creatives, and download original files.</p>
        </div>
        {canEdit && <button type="button" className="btn-primary min-h-11" onClick={() => setAdding(true)}><UiIcon name="plus" />Add festival</button>}
      </header>

      <div className="card festive-controls">
        <nav className="festive-year" aria-label="Festival year">
          {year > 1900 && <Link className="festive-action" to={toPeriod(year - 1)} aria-label="Previous year"><UiIcon name="chevron-left" /></Link>}
          <strong>{year}</strong>
          {year < 9999 && <Link className="festive-action" to={toPeriod(year + 1)} aria-label="Next year"><UiIcon name="chevron-right" /></Link>}
        </nav>
        <label className="festive-control"><span className="sr-only">Festival month</span>
          <select value={month} onChange={e => navigate(toPeriod(year, e.target.value))}>
            <option value="">All months</option>
            {months.map(value => <option key={value} value={value}>{monthLabel(value)}</option>)}
          </select>
        </label>
        <label className="festive-control"><span className="sr-only">Search festivals and creatives</span>
          <input type="search" value={search} placeholder="Search festivals and creatives…" onChange={e => setSearch(e.target.value)} />
        </label>
      </div>

      {loading && <p role="status" className="card">Loading festival library…</p>}
      {loadError && <div role="alert" className="card festive-error">
        Some festival data could not be loaded.
        <button className="festive-action" type="button" onClick={() => { void items.refetch(); void special.refetch() }}>Try again</button>
      </div>}
      {!hasMovableDates(year) && <p className="festive-muted">This year shows fixed holidays and dates added in this workspace. Movable festival dates are available for 2026 and 2027.</p>}

      {!loading && selectedMonths.map(value => {
        const festivalRows = festivals.filter(festival => festival.date.slice(5, 7) === value)
          .map(festival => ({ ...festival, creatives: festival.name.toLowerCase().includes(term)
            ? festival.creatives : festival.creatives.filter(item => item.title?.toLowerCase().includes(term)) }))
          .filter(festival => festival.name.toLowerCase().includes(term) || festival.creatives.length > 0)
        if (term && !festivalRows.length && selectedMonths.length > 1) return null
        return <section key={value} className="card festive-month">
          <h2>{formatMonthYear(year, Number(value) - 1)}</h2>
          {festivalRows.length === 0 && <p className="festive-muted">{term ? 'No matching festivals or creatives.' : 'No festivals listed for this month.'}</p>}
          {festivalRows.map(festival => <article className="festive-occasion" key={festival.key}>
            <div className="festive-occasion-head">
              <div><time dateTime={festival.date}>{dateLabel(festival.date)}</time><h3>{festival.name}</h3></div>
              {canEdit && <Link className="festive-action" to={creativeUrl(festival, period!)}>Add creative<span className="sr-only"> for {festival.name}</span></Link>}
            </div>
            {festival.creatives.length ? <div className="festive-grid">
              {festival.creatives.map(item => <CreativeCard key={item.id} item={item} onOpen={() => setOpenId(item.id)} />)}
            </div> : <p className="festive-muted">{term ? 'No matching creatives.' : 'No creatives yet.'}</p>}
          </article>)}
        </section>
      })}
      {!loading && term && !month && !festivals.some(f => f.name.toLowerCase().includes(term) || f.creatives.some(i => i.title?.toLowerCase().includes(term))) &&
        <p className="card">No matching festivals or creatives in {year}.</p>}
      {activeItem && <CreativeDetails key={activeItem.id} item={activeItem} period={period!} canEdit={canEdit} onClose={() => setOpenId(undefined)} />}
      {adding && canEdit && <AddFestival key={year} year={year} month={month} onClose={() => setAdding(false)} />}
    </div>
  )
}
