import dayjs, { type Dayjs } from 'dayjs'

export const datePresets = ['Today', 'This week', 'This month', 'Last month', 'Year to date', 'This year'] as const

export type DatePreset = (typeof datePresets)[number]

export function reportDates(preset: DatePreset, today = dayjs()): [Dayjs, Dayjs] {
  switch (preset) {
    case 'Today':
      return [today, today]

    case 'This week': {
      const monday = today.subtract((today.day() + 6) % 7, 'day')

      return [monday, monday.add(6, 'day')]
    }

    case 'This month':
      return [today.startOf('month'), today.endOf('month')]

    case 'Last month': {
      const last = today.subtract(1, 'month')

      return [last.startOf('month'), last.endOf('month')]
    }

    case 'Year to date':
      return [today.startOf('year'), today]
    case 'This year':
      return [today.startOf('year'), today.endOf('year')]
  }
}

export function validRange(from: Dayjs, to: Dayjs) {
  return from.isValid() && to.isValid() && !from.isAfter(to, 'day')
}

export function validPriorPeriod(reportStart: Dayjs, from: Dayjs, to = from) {
  return validRange(from, to) && to.isBefore(reportStart, 'day')
}
