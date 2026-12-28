import { isAxiosError } from 'axios'

export function replayUnavailable(error: unknown) {
  return isAxiosError(error) && error.response?.status === 503 &&
    error.response.data?.code === 'financial_command_replay_unavailable'
}

// Axios keeps class instances by reference when merging request config. This
// local flag survives API adapters that discard the response code on rejection.
export class FinancialReplay {
  unavailable = false
}
