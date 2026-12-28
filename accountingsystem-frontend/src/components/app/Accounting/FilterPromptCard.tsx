import { Paper, Stack, Typography } from '@mui/material'

// Props for this functional component
interface CardProps {
  mainText: string
  subText: string
}

function FilterPromptCard({ mainText, subText }: CardProps) {
  return (
    <Paper sx={{ p: { xs: 4, sm: 6 } }}>
      <Stack gap={2} sx={{ maxWidth: 520, mx: 'auto', textAlign: 'center' }} alignItems='center'>
        <Typography variant='h5'>{mainText}</Typography>
        <Typography variant='body2' color='text.secondary'>
          {subText}
        </Typography>
      </Stack>
    </Paper>
  )
}

export default FilterPromptCard
