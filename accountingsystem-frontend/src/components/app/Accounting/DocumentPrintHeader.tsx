import Box from '@mui/material/Box'
import Typography from '@mui/material/Typography'

type DocumentPrintHeaderProps = {
  companyName: string
  documentTitle: string
  subtitle?: string
}

export default function DocumentPrintHeader({ companyName, documentTitle, subtitle }: DocumentPrintHeaderProps) {
  return (
    <Box
      className='document-print-header'
      sx={{
        display: 'none',
        '@media print': {
          display: 'block',
          color: '#111827',
          mb: 4,
          pb: 3,
          borderBottom: '2px solid',
          overflowWrap: 'anywhere',
          breakInside: 'avoid'
        }
      }}
    >
      <Typography sx={{ fontSize: 18, lineHeight: 1.2, fontWeight: 700 }}>{companyName}</Typography>
      <Typography sx={{ mt: 2.5, pt: 1.5, borderTop: '1px solid #d1d5db', fontSize: 18, fontWeight: 800 }}>
        {documentTitle}
      </Typography>
      {subtitle && <Typography sx={{ fontSize: 10.5 }}>{subtitle}</Typography>}
    </Box>
  )
}
