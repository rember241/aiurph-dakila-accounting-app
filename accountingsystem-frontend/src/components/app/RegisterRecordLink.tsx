import Link from 'next/link'

import ButtonBase from '@mui/material/ButtonBase'
import Stack from '@mui/material/Stack'
import Typography from '@mui/material/Typography'

type RecordLabelProps = {
  label: string
  caption: string
  summary?: string
}

type RegisterRecordLinkProps = RecordLabelProps & {
  tabIndex: 0 | -1
} & ({ href: string } | { onOpen: () => void; action: string })

export default function RegisterRecordLink(props: RegisterRecordLinkProps) {
  const { label, caption, summary, tabIndex } = props

  const sx = {
    height: '100%',
    minHeight: 44,
    minWidth: 44,
    width: '100%',
    justifyContent: 'center',
    color: 'var(--primary-action-color)',
    borderRadius: 1,
    '&:hover': { bgcolor: 'action.hover' },
    '&:focus-visible': { outline: '2px solid currentColor', outlineOffset: -2 }
  }

  const content = (
    <>
      <Typography
        component='span'
        variant='body2'
        fontWeight={700}
        noWrap
        sx={{ color: 'inherit', textDecoration: 'underline', textUnderlineOffset: '0.15em' }}
      >
        {label}
      </Typography>
      <Typography component='span' variant='caption' color='text.secondary' noWrap>
        {caption}
      </Typography>
      {summary && (
        <Typography component='span' variant='caption' color='text.primary' noWrap>
          {summary}
        </Typography>
      )}
    </>
  )

  if ('onOpen' in props) {
    return (
      <ButtonBase
        tabIndex={tabIndex}
        onClick={props.onOpen}
        aria-label={`${props.action} ${label}, ${caption}`}
        title={label}
        sx={{ ...sx, flexDirection: 'column', alignItems: 'stretch', textAlign: 'start' }}
      >
        {content}
      </ButtonBase>
    )
  }

  return (
    <Stack component={Link} href={props.href} prefetch={false} tabIndex={tabIndex} title={label} sx={sx}>
      {content}
    </Stack>
  )
}
