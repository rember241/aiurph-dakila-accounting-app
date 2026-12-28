'use client'

// React Imports
import type { HTMLAttributes, ReactElement } from 'react'

// Hook Imports
import useVerticalNav from '../../hooks/useVerticalNav'

// Icon Imports
import CloseIcon from '../../svg/Close'
import RadioCircleIcon from '../../svg/RadioCircle'
import RadioCircleMarkedIcon from '../../svg/RadioCircleMarked'

type NavCollapseIconsProps = HTMLAttributes<HTMLButtonElement> & {
  closeIcon?: ReactElement
  lockedIcon?: ReactElement
  unlockedIcon?: ReactElement
  onClick?: () => void
  onClose?: () => void
}

const NavCollapseIcons = (props: NavCollapseIconsProps) => {
  // Props
  const { closeIcon, lockedIcon, unlockedIcon, onClick, onClose, ...rest } = props

  // Hooks
  const { isCollapsed, collapseVerticalNav, isBreakpointReached, toggleVerticalNav } = useVerticalNav()

  // Handle Lock / Unlock Icon Buttons click
  const handleClick = (action: 'lock' | 'unlock') => {
    // Setup the verticalNav to be locked or unlocked
    const collapse = action === 'lock' ? false : true

    // Tell the verticalNav to lock or unlock
    collapseVerticalNav(collapse)

    // Call onClick function if passed
    onClick && onClick()
  }

  // Handle Close button click
  const handleClose = () => {
    // Close verticalNav using toggle verticalNav function
    toggleVerticalNav(false)

    // Call onClose function if passed
    onClose && onClose()
  }

  return (
    <button
      type='button'
      aria-label={isBreakpointReached ? 'Close navigation' : isCollapsed ? 'Expand navigation' : 'Collapse navigation'}
      aria-expanded={isBreakpointReached ? undefined : !isCollapsed}
      style={{
        display: 'grid',
        placeItems: 'center',
        minWidth: 36,
        minHeight: 44,
        cursor: 'pointer',
        color: 'inherit',
        background: 'transparent',
        border: 0
      }}
      onClick={isBreakpointReached ? handleClose : () => handleClick(isCollapsed ? 'lock' : 'unlock')}
      {...rest}
    >
      {isBreakpointReached
        ? (closeIcon ?? <CloseIcon />)
        : isCollapsed
          ? (unlockedIcon ?? <RadioCircleIcon />)
          : (lockedIcon ?? <RadioCircleMarkedIcon />)}
    </button>
  )
}

export default NavCollapseIcons
