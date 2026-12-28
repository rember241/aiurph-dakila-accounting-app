'use client'

// React Imports
import { useRef, useState } from 'react'

// Next Imports
import { useRouter } from 'next/navigation'

// MUI Imports
import { styled } from '@mui/material/styles'
import Badge from '@mui/material/Badge'
import IconButton from '@mui/material/IconButton'
import Menu from '@mui/material/Menu'
import ListSubheader from '@mui/material/ListSubheader'
import Typography from '@mui/material/Typography'
import Divider from '@mui/material/Divider'
import MenuItem from '@mui/material/MenuItem'

// Component Imports
import CustomAvatar from '@core/components/mui/Avatar'

// Hook Imports
import { useSettings } from '@core/hooks/useSettings'
import { useMeQuery } from '@/features/auth/api/auth.queries'
import { useCurrentTenantAccess } from '@/features/auth/access/components/CurrentTenantAccessProvider'
import { APP_ABILITIES } from '@/features/auth/access/model/access.schema'
import { useAppearance } from '@/features/appearance/AppearanceProvider'
import { ProfileSettingsDialog } from '@/features/appearance/ProfileSettingsDialog'

// Styled component for badge content
const BadgeContentSpan = styled('span')({
  width: 8,
  height: 8,
  borderRadius: '50%',
  cursor: 'pointer',
  backgroundColor: 'var(--mui-palette-success-main)',
  boxShadow: '0 0 0 2px var(--mui-palette-background-paper)'
})

const UserDropdown = () => {
  // States
  const [open, setOpen] = useState(false)
  const [profileOpen, setProfileOpen] = useState(false)

  // User
  const { data } = useMeQuery()
  const { actorId, saving } = useAppearance()
  const access = useCurrentTenantAccess()
  const user = data?.user?.id === actorId ? data.user : null
  const name = user?.name ?? 'User'
  const email = user?.email ?? ''
  const companyName = user?.company?.name
  const avatarUrl = user?.avatar_url ?? undefined
  const canManageRoles = access.can(APP_ABILITIES.rolesRead)

  // Refs
  const anchorRef = useRef<HTMLButtonElement>(null)

  // Hooks
  const router = useRouter()

  const { settings } = useSettings()

  const handleUserLogout = () => {
    // Route through a server-side logout endpoint so the redirect and
    // cookie expiration happen in the same navigation response.
    window.location.replace('/logout')
  }

  return (
    <>
      {companyName && (
        <Typography
          variant='body2'
          noWrap
          title={companyName}
          sx={{ display: { xs: 'none', md: 'block' }, maxWidth: '18vw', fontWeight: 600 }}
        >
          {companyName}
        </Typography>
      )}
      <IconButton
        ref={anchorRef}
        aria-label='Account menu'
        aria-haspopup='menu'
        aria-expanded={open}
        onClick={() => setOpen(true)}
        className='mis-2.5'
        sx={{ p: 0.5, '&.Mui-focusVisible': { outline: '2px solid var(--mui-palette-text-primary)' } }}
      >
        <Badge
          overlap='circular'
          badgeContent={<BadgeContentSpan />}
          anchorOrigin={{ vertical: 'bottom', horizontal: 'right' }}
        >
          <CustomAvatar alt={name} src={avatarUrl}>
            {name.charAt(0).toUpperCase() || 'U'}
          </CustomAvatar>
        </Badge>
      </IconButton>
      <Menu
        open={open}
        onClose={() => setOpen(false)}
        anchorOrigin={{ vertical: 'bottom', horizontal: 'right' }}
        transformOrigin={{ vertical: 'top', horizontal: 'right' }}
        anchorEl={anchorRef.current}
        slotProps={{
          list: { 'aria-label': 'Account menu' },
          paper: {
            className: settings.skin === 'bordered' ? 'border shadow-none' : 'shadow-lg',
            sx: { minWidth: 240, mt: 2 }
          }
        }}
      >
        <ListSubheader disableSticky className='flex items-center plb-2 pli-5 gap-2' role='presentation'>
          <CustomAvatar size={40} alt={name} src={avatarUrl}>
            {name.charAt(0).toUpperCase() || 'U'}
          </CustomAvatar>
          <div className='flex items-start flex-col' style={{ minWidth: 0 }}>
            <Typography variant='h6' sx={{ overflowWrap: 'anywhere' }}>{name}</Typography>
            <Typography variant='body2' color='text.secondary' sx={{ overflowWrap: 'anywhere' }}>
              {email}
            </Typography>
            {companyName && (
              <Typography variant='body2' sx={{ maxWidth: 'min(58vw, 240px)', overflowWrap: 'anywhere' }}>
                {companyName}
              </Typography>
            )}
          </div>
        </ListSubheader>
        <Divider component='li' className='mlb-1' />
        <MenuItem
          className='gap-3'
          aria-haspopup='dialog'
          disabled={saving || !user}
          sx={{ minHeight: 44 }}
          onClick={() => {
            setOpen(false)
            setProfileOpen(true)
          }}
        >
          <i aria-hidden className='bx-user' />
          <Typography color='text.primary'>Profile settings</Typography>
        </MenuItem>
        {canManageRoles ? (
          <MenuItem
            className='gap-3'
            onClick={() => {
              setOpen(false)
              router.push('/users/roles')
            }}
          >
            <i className='bx-shield' />
            <Typography color='text.primary'>Roles & Permissions</Typography>
          </MenuItem>
        ) : null}
        <MenuItem className='gap-3' onClick={handleUserLogout}>
          <i className='bx-power-off' />
          <Typography color='text.primary'>Logout</Typography>
        </MenuItem>
      </Menu>
      <ProfileSettingsDialog
        open={profileOpen}
        name={name}
        email={email}
        onClose={() => setProfileOpen(false)}
        onExited={() => anchorRef.current?.focus()}
      />
    </>
  )
}

export default UserDropdown
