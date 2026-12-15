// Builds a table into a real .pdf file and downloads it, with no PDF library. The browser draws each
// page (so Khmer and other scripts that need letter shaping come out right, which PDF libraries'
// own text drawing gets wrong), and the pages are written into the PDF as images. A4 landscape;
// rows are never cut between pages, the column headings repeat on every page, and pages are numbered.

const PAGE = { width: 1123, height: 794, margin: 34, footer: 22 } // A4 landscape at 96 CSS px per inch
const SCALE = 2 // pixels per CSS px: sharp text when printed
const POINTS = { width: 842, height: 595 } // A4 landscape in PDF points

// System fonts only: a page drawn as an image can't load the site's web fonts, and the measurements
// below must use the same fonts as the drawing.
const STYLE = `
  .pdf-page { box-sizing: border-box; width: ${PAGE.width}px; height: ${PAGE.height}px; padding: ${PAGE.margin}px; background: #fff; color: #18324b;
    font: 11px/1.35 "Segoe UI", "Khmer UI", "Noto Sans Khmer", "Leelawadee UI", Arial, sans-serif; position: relative; }
  .pdf-page * { box-sizing: border-box; }
  .pdf-title { margin: 0 0 12px; }
  .pdf-title h1 { margin: 0 0 3px; font-size: 18px; color: #0f1c2e; }
  .pdf-title p { margin: 0; color: #61758a; font-size: 12px; }
  .pdf-page table { width: 100%; border-collapse: collapse; table-layout: fixed; }
  .pdf-page th, .pdf-page td { padding: 5px 6px; border: 1px solid #d9e2e9; text-align: left; vertical-align: top; overflow-wrap: anywhere; word-break: break-word; }
  .pdf-page th { background: #eaf3f1; color: #17365f; font-size: 10px; font-weight: 700; }
  .pdf-page tbody tr:nth-child(even) td { background: #f7f9fb; }
  .pdf-footer { position: absolute; left: ${PAGE.margin}px; right: ${PAGE.margin}px; bottom: ${PAGE.margin - 18}px; display: flex; justify-content: space-between; color: #8295aa; font-size: 10px; }
`

// Text for XHTML: escaped, and without control characters, which XML does not allow.
const xml = (value) => String(value ?? '')
  // Control characters are invalid in XML, so they are stripped on purpose.
  // eslint-disable-next-line no-control-regex
  .replace(/[\u0000-\u0008\u000B\u000C\u000E-\u001F]/g, '')
  .replace(/[&<>"']/g, (character) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[character]))

const titleHtml = (title, subtitle) => `<div class="pdf-title"><h1>${xml(title)}</h1>${subtitle ? `<p>${xml(subtitle)}</p>` : ''}</div>`
const headHtml = (headers) => `<thead><tr>${headers.map((header) => `<th>${xml(header)}</th>`).join('')}</tr></thead>`
const rowHtml = (row) => `<tr>${row.map((value) => `<td>${xml(value)}</td>`).join('')}</tr>`
const colgroupHtml = (widths) => `<colgroup>${widths.map((width) => `<col style="width:${width}px" />`).join('')}</colgroup>`

/** Lay the whole table out once to fix the column widths, then measure every row at those widths. */
const measure = (title, subtitle, headers, rows) => {
  const host = document.createElement('div')
  host.setAttribute('aria-hidden', 'true')
  host.style.cssText = 'position:fixed;left:-30000px;top:0;visibility:hidden;pointer-events:none;'
  host.innerHTML = `<style>${STYLE}</style><div class="pdf-page" style="height:auto">${titleHtml(title, subtitle)}<table style="table-layout:auto">${headHtml(headers)}<tbody>${rows.map(rowHtml).join('')}</tbody></table></div>`
  document.body.appendChild(host)
  try {
    const widths = [...host.querySelectorAll('thead th')].map((cell) => cell.getBoundingClientRect().width)
    const table = host.querySelector('table')
    table.style.tableLayout = 'fixed'
    table.insertAdjacentHTML('afterbegin', colgroupHtml(widths))
    return {
      widths,
      title: host.querySelector('.pdf-title').getBoundingClientRect().height + 12,
      head: host.querySelector('thead').getBoundingClientRect().height,
      rows: [...host.querySelectorAll('tbody tr')].map((row) => row.getBoundingClientRect().height),
    }
  } finally {
    host.remove()
  }
}

/** Rows per page: as many whole rows as fit; a row taller than a page gets a page of its own. */
const paginate = (sizes) => {
  const usable = PAGE.height - 2 * PAGE.margin - PAGE.footer - sizes.head
  const pages = [[]]
  let used = sizes.title
  sizes.rows.forEach((height, index) => {
    if (used + height > usable && pages[pages.length - 1].length) {
      pages.push([])
      used = 0
    }
    pages[pages.length - 1].push(index)
    used += height
  })
  return pages
}

/** One page drawn by the browser into a JPEG. */
const drawPage = async (html) => {
  const svg = `<svg xmlns="http://www.w3.org/2000/svg" width="${PAGE.width}" height="${PAGE.height}"><foreignObject x="0" y="0" width="${PAGE.width}" height="${PAGE.height}"><div xmlns="http://www.w3.org/1999/xhtml"><style>${STYLE}</style>${html}</div></foreignObject></svg>`
  const image = new Image()
  image.src = `data:image/svg+xml;charset=utf-8,${encodeURIComponent(svg)}`
  await image.decode()
  const canvas = document.createElement('canvas')
  canvas.width = PAGE.width * SCALE
  canvas.height = PAGE.height * SCALE
  const context = canvas.getContext('2d')
  context.fillStyle = '#fff'
  context.fillRect(0, 0, canvas.width, canvas.height)
  context.drawImage(image, 0, 0, canvas.width, canvas.height)
  // Some browsers (Safari) refuse to export a canvas that drew HTML; that throws here.
  const blob = await new Promise((resolve, reject) => {
    try { canvas.toBlob((result) => (result ? resolve(result) : reject(new Error('This browser could not draw the PDF page.'))), 'image/jpeg', 0.92) } catch (error) { reject(error) }
  })
  return { jpeg: new Uint8Array(await blob.arrayBuffer()), width: canvas.width, height: canvas.height }
}

/** A minimal PDF: one full-page JPEG image per page. */
const buildPdf = (pages) => {
  const encoder = new TextEncoder()
  const chunks = []
  const offsets = []
  let length = 0
  const write = (part) => {
    const bytes = typeof part === 'string' ? encoder.encode(part) : part
    chunks.push(bytes)
    length += bytes.length
  }
  const object = (id, ...parts) => {
    offsets[id] = length
    write(`${id} 0 obj\n`)
    parts.forEach(write)
    write('\nendobj\n')
  }
  const pageId = (index) => 3 + index * 3

  write('%PDF-1.4\n%âãÏÓ\n')
  object(1, '<< /Type /Catalog /Pages 2 0 R >>')
  object(2, `<< /Type /Pages /Kids [${pages.map((_, index) => `${pageId(index)} 0 R`).join(' ')}] /Count ${pages.length} >>`)
  pages.forEach((page, index) => {
    const id = pageId(index)
    const content = `q ${POINTS.width} 0 0 ${POINTS.height} 0 0 cm /Im${index} Do Q`
    object(id, `<< /Type /Page /Parent 2 0 R /MediaBox [0 0 ${POINTS.width} ${POINTS.height}] /Resources << /XObject << /Im${index} ${id + 2} 0 R >> >> /Contents ${id + 1} 0 R >>`)
    object(id + 1, `<< /Length ${encoder.encode(content).length} >>\nstream\n${content}\nendstream`)
    object(id + 2, `<< /Type /XObject /Subtype /Image /Width ${page.width} /Height ${page.height} /ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /DCTDecode /Length ${page.jpeg.length} >>\nstream\n`, page.jpeg, '\nendstream')
  })
  const count = pageId(pages.length)
  const xref = length
  write(`xref\n0 ${count}\n0000000000 65535 f \n`)
  for (let id = 1; id < count; id++) write(`${String(offsets[id]).padStart(10, '0')} 00000 n \n`)
  write(`trailer\n<< /Size ${count} /Root 1 0 R >>\nstartxref\n${xref}\n%%EOF\n`)
  return new Blob(chunks, { type: 'application/pdf' })
}

/**
 * Download `rows` (arrays of cell values) under `headers` as `${fileName}.pdf`.
 * `onProgress(done, total)` is called as pages are drawn. Throws when the browser can't draw pages.
 */
export const downloadTablePdf = async ({ fileName, title, subtitle = '', headers, rows, onProgress = () => {} }) => {
  const sizes = measure(title, subtitle, headers, rows)
  const pageRows = paginate(sizes)
  const pages = []
  for (const [index, rowIndexes] of pageRows.entries()) {
    const html = `<div class="pdf-page">${index === 0 ? titleHtml(title, subtitle) : ''}<table>${colgroupHtml(sizes.widths)}${headHtml(headers)}<tbody>${rowIndexes.map((row) => rowHtml(rows[row])).join('')}</tbody></table><div class="pdf-footer"><span>${xml(title)}</span><span>Page ${index + 1} of ${pageRows.length}</span></div></div>`
    pages.push(await drawPage(html))
    onProgress(index + 1, pageRows.length)
    // Let the page repaint between pages of a long list.
    await new Promise((resolve) => setTimeout(resolve))
  }
  const url = URL.createObjectURL(buildPdf(pages))
  const link = document.createElement('a')
  link.href = url
  link.download = `${String(fileName || 'export').replace(/[\\/:*?"<>|]+/g, '').trim() || 'export'}.pdf`
  document.body.appendChild(link)
  link.click()
  link.remove()
  setTimeout(() => URL.revokeObjectURL(url), 10000)
  return pageRows.length
}
