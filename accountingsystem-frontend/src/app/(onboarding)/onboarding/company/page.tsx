import { redirect } from 'next/navigation'

import { getServerAuthenticatedUser } from '@/lib/server-session'
import CompanyOnboardingPage from '@views/onboarding/company/CompanyOnboardingPage'

export default async function Page() {
  const user = await getServerAuthenticatedUser()

  if (!user) redirect('/login')

  return <CompanyOnboardingPage actorId={user.id} />
}
