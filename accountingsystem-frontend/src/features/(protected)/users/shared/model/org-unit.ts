import { z } from 'zod'

export const orgUnitTypeSchema = z.enum(['head_office', 'branch', 'department', 'team'])
export const orgUnitStatusSchema = z.enum(['active', 'inactive'])
export type OrgUnitType = z.infer<typeof orgUnitTypeSchema>
export type OrgUnitStatus = z.infer<typeof orgUnitStatusSchema>

export function getOrgUnitTypeLabel(type: OrgUnitType) {
  return { head_office: 'Head Office', branch: 'Branch', department: 'Department', team: 'Team' }[type]
}
