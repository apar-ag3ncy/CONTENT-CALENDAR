import type { CalendarSection, ContentItem } from '../types/database'

export const CALENDAR_SECTION_LABELS: Record<CalendarSection, string> = {
  festive: 'Festive',
  social: 'Social Media',
  exhibition: 'Exhibition',
}

export const CALENDAR_SECTIONS = Object.keys(CALENDAR_SECTION_LABELS) as CalendarSection[]

export function isCalendarSection(value: string | null): value is CalendarSection {
  return CALENDAR_SECTIONS.some(section => section === value)
}

export function sectionsForEntry(item: ContentItem): CalendarSection[] {
  return item.calendar_sections?.length ? item.calendar_sections : [item.is_festive ? 'festive' : 'social']
}

export function calendarSectionPath(section: CalendarSection, period?: string) {
  const base = section === 'festive' ? '/festive' : '/calendar/' + section
  return period ? `${base}/${period}` : base
}
