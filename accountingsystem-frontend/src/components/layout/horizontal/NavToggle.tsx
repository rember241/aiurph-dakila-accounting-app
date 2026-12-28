import IconButton from '@mui/material/IconButton'

// Hook Imports
import useVerticalNav from '@menu/hooks/useVerticalNav'
import useHorizontalNav from '@menu/hooks/useHorizontalNav'

const NavToggle = () => {
  // Hooks
  const { toggleVerticalNav, isToggled } = useVerticalNav()
  const { isBreakpointReached } = useHorizontalNav()

  // Toggle Vertical Nav
  const handleClick = () => {
    toggleVerticalNav()
  }

  return isBreakpointReached ? (
    <IconButton
      aria-label='Toggle navigation'
      aria-expanded={!!isToggled}
      onClick={handleClick}
      sx={{ width: 44, height: 44 }}
    >
      <i className='bx-menu text-[22px]' aria-hidden='true' />
    </IconButton>
  ) : null
}

export default NavToggle
