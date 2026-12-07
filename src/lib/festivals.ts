import type { ContentItem, SpecialDay } from '../types/database'
import { isValidISODate } from './dates'

type Occasion = { date: string; name: string }
export type Festival = Occasion & { key: string; creatives: ContentItem[] }

const fixed: [string, string][] = [
  ['01-01', 'New Year’s Day'], ['01-26', 'Republic Day'],
  ['02-19', 'Shivaji Jayanti'], ['04-14', 'Ambedkar Jayanti'],
  ['05-01', 'Maharashtra Day'], ['08-15', 'Independence Day'],
  ['10-02', 'Gandhi Jayanti'], ['12-24', 'Christmas Eve'], ['12-25', 'Christmas'],
]

// Central gazetted holidays and selected regional observances. Keep movable
// dates year-specific. Local and moon-sighting dates can vary.
// https://www.iirs.gov.in/holidaycalender
// https://www.pib.gov.in/PressReleasePage.aspx?PRID=2187285&lang=1&reg=3
// https://www.pib.gov.in/PressReleasePage.aspx?PRID=2333136&lang=2&reg=48
// Dhanteras: Central Railway 2026 calendar and the 2027 district judiciary holiday list.
const movable: Record<number, [string, string][]> = {
  2026: [
    ['01-14', 'Makar Sankranti'], ['01-14', 'Pongal'], ['01-23', 'Vasant Panchami'],
    ['02-15', 'Maha Shivaratri'], ['03-03', 'Holika Dahan'], ['03-04', 'Holi'],
    ['03-19', 'Gudi Padwa'], ['03-19', 'Ugadi'], ['03-21', 'Eid al-Fitr'],
    ['03-26', 'Ram Navami'], ['03-31', 'Mahavir Jayanti'], ['04-03', 'Good Friday'],
    ['04-05', 'Easter'], ['04-14', 'Vaisakhi'], ['04-15', 'Bohag Bihu'],
    ['05-01', 'Buddha Purnima'], ['05-27', 'Eid al-Adha'], ['06-26', 'Muharram'],
    ['07-16', 'Rath Yatra'], ['08-15', 'Parsi New Year'], ['08-26', 'Onam'],
    ['08-26', 'Milad-un-Nabi'], ['08-28', 'Raksha Bandhan'], ['09-04', 'Janmashtami'],
    ['09-14', 'Ganesh Chaturthi'], ['10-20', 'Dussehra'], ['10-29', 'Karwa Chauth'],
    ['11-06', 'Dhanteras'], ['11-08', 'Diwali'], ['11-09', 'Govardhan Puja'], ['11-11', 'Bhai Dooj'],
    ['11-15', 'Chhath Puja'], ['11-24', 'Guru Nanak Jayanti'],
  ],
  2027: [
    ['01-14', 'Makar Sankranti'], ['01-15', 'Pongal'], ['02-11', 'Vasant Panchami'],
    ['03-06', 'Maha Shivaratri'], ['03-10', 'Eid al-Fitr'], ['03-22', 'Holika Dahan'],
    ['03-23', 'Holi'], ['03-26', 'Good Friday'], ['03-28', 'Easter'],
    ['04-07', 'Gudi Padwa'], ['04-07', 'Ugadi'], ['04-14', 'Vaisakhi'],
    ['04-15', 'Ram Navami'], ['04-15', 'Bohag Bihu'], ['04-19', 'Mahavir Jayanti'],
    ['05-17', 'Eid al-Adha'], ['05-20', 'Buddha Purnima'], ['06-16', 'Muharram'],
    ['07-05', 'Rath Yatra'], ['08-15', 'Milad-un-Nabi'], ['08-15', 'Parsi New Year'],
    ['08-17', 'Raksha Bandhan'], ['08-25', 'Janmashtami'], ['09-04', 'Ganesh Chaturthi'],
    ['09-12', 'Onam'], ['10-09', 'Dussehra'], ['10-18', 'Karwa Chauth'],
    ['10-27', 'Dhanteras'], ['10-29', 'Diwali'], ['10-30', 'Govardhan Puja'], ['10-31', 'Bhai Dooj'],
    ['11-04', 'Chhath Puja'], ['11-14', 'Guru Nanak Jayanti'],
  ],
}

export const hasMovableDates = (year: number) => Boolean(movable[year])

function nameKey(name: string) {
  return name.normalize('NFKC').toLowerCase().replace(/[\s'’.-]+/g, '')
}

const aliases: Record<string, string> = {
  deepavali: 'Diwali',
  deepawali: 'Diwali',
  ramzan: 'Eid al-Fitr',
  eidulfitr: 'Eid al-Fitr',
  bakrid: 'Eid al-Adha',
  ganeshutsav: 'Ganesh Chaturthi',
  vinayakachaturthi: 'Ganesh Chaturthi',
  gudipadava: 'Gudi Padwa',
  vijayadashami: 'Dussehra',
  bhaiduj: 'Bhai Dooj',
}

function festivalKey(name: string) {
  const key = nameKey(name)
  return Object.prototype.hasOwnProperty.call(aliases, key) ? nameKey(aliases[key]) : key
}

export function festivalCalendar(year: number, specialDays: SpecialDay[], items: ContentItem[]): Festival[] {
  const days: Occasion[] = [
    ...[...fixed, ...(movable[year] ?? [])].map(([date, name]) => ({ date: `${year}-${date}`, name })),
    ...specialDays.map(({ date, label }) => ({ date, name: label.trim() })),
  ]
  const yearPrefix = `${year}-`
  const festivals = new Map<string, Festival>()
  function add(day: Occasion, key: string) {
    const festival: Festival = { ...day, key, creatives: [] }
    festivals.set(key, festival)
    return festival
  }
  for (const day of days) {
    if (!day.name || !day.date?.startsWith(yearPrefix) || !isValidISODate(day.date)) continue
    const key = `${day.date}:${festivalKey(day.name)}`
    if (!festivals.has(key)) add(day, key)
  }
  // Tagged posts can be scheduled before their festival. A date match wins
  // when a workspace celebrates the same occasion on multiple dates.
  const datesByName = new Map<string, Festival[]>()
  for (const festival of festivals.values()) {
    const key = festivalKey(festival.name)
    datesByName.set(key, [...(datesByName.get(key) ?? []), festival])
  }
  for (const item of items) {
    if (!item.is_festive || !item.date.startsWith(yearPrefix)) continue
    const name = item.festival_name?.trim() || 'Other festive creatives'
    const nameId = festivalKey(name)
    const candidates = datesByName.get(nameId) ?? []
    const matched = candidates.find(festival => festival.date === item.date)
      ?? (candidates.length === 1 ? candidates[0] : undefined)
    const key = `${item.date.slice(0, 7)}:${nameId}`
    const festival = matched ?? festivals.get(key) ?? add({ date: item.date, name }, key)
    if (!matched && item.date < festival.date) festival.date = item.date
    festival.creatives.push(item)
  }
  return [...festivals.values()].sort((a, b) => a.date.localeCompare(b.date) || a.name.localeCompare(b.name))
}

export function festivalNamesForDates(dates: string[], specialDays: SpecialDay[]) {
  const requested = new Set(dates)
  const years = new Set(dates.map(date => Number(date.slice(0, 4))))
  const byDate = new Map<string, string[]>()
  for (const year of years) {
    for (const { date, name } of festivalCalendar(year, specialDays, [])) {
      if (!requested.has(date)) continue
      const names = byDate.get(date)
      if (names) names.push(name)
      else byDate.set(date, [name])
    }
  }
  return byDate
}

/** Save external share links as links. The storage provider controls access. */
export function storageLink(raw: string | null | undefined): URL | null {
  if (!raw?.trim()) return null
  try {
    const url = new URL(raw.trim())
    return url.protocol === 'https:' && !url.username && !url.password ? url : null
  } catch {
    return null
  }
}
