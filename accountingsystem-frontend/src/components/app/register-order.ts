export type RegisterOrder<Field extends string> = {
  page: number
  perPage: number
  sortField: Field
  sortDir: 'asc' | 'desc'
}

export function initialOrder<Field extends string>(sortField: Field): RegisterOrder<Field> {
  return { page: 1, perPage: 10, sortField, sortDir: 'desc' }
}

export function changeOrder<Field extends string>(
  current: RegisterOrder<Field>,
  change: Partial<RegisterOrder<Field>>
) {
  return { ...current, page: 1, ...change }
}
