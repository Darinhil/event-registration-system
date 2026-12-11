const XML_NS = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main'
const REL_NS = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships'
const DOC_REL_NS = 'http://schemas.openxmlformats.org/package/2006/relationships'

const escapeXml = (value) => String(value ?? '').replace(/[\u0000-\u0008\u000b\u000c\u000e-\u001f]/g, '').replaceAll('&', '&amp;').replaceAll('<', '&lt;').replaceAll('>', '&gt;').replaceAll('"', '&quot;').replaceAll("'", '&apos;')
const columnName = (index) => {
  let name = ''
  for (let value = index + 1; value; value = Math.floor((value - 1) / 26)) name = String.fromCharCode(65 + ((value - 1) % 26)) + name
  return name
}
const makeCell = (reference, value, style) => `<c r="${reference}" s="${style}" t="inlineStr"><is><t xml:space="preserve">${escapeXml(value)}</t></is></c>`

const worksheetXml = (sheet, workbookInfo) => {
  const bodyRows = [
    [sheet.title, ''],
    ['Full Name', workbookInfo.fullName],
    ['Staff ID', workbookInfo.staffId],
    ['', ''],
    ['Field', 'Information'],
    ...sheet.rows,
  ]
  const rowsXml = bodyRows.map((cells, rowIndex) => {
    const rowNumber = rowIndex + 1
    const isSection = rowIndex >= 5 && String(cells[0] || '').startsWith('__SECTION__:')
    const height = rowIndex === 0 ? 32 : rowIndex < 3 ? 23 : rowIndex === 3 ? 10 : rowIndex === 4 ? 27 : isSection ? 25 : Math.min(150, Math.max(24, String(cells[1] ?? '').split('\n').length * 18 + 10))
    const attributes = ` r="${rowNumber}" ht="${height}" customHeight="1"`
    if (rowIndex === 3) return `<row${attributes}/>`
    const valueA = isSection ? String(cells[0]).slice('__SECTION__:'.length) : cells[0]
    const styleA = rowIndex === 0 ? 1 : rowIndex === 1 || rowIndex === 2 ? 2 : rowIndex === 4 ? 4 : isSection ? 9 : rowIndex % 2 === 1 ? 5 : 7
    const styleB = rowIndex === 0 ? 1 : rowIndex === 1 || rowIndex === 2 ? 3 : rowIndex === 4 ? 4 : isSection ? 9 : rowIndex % 2 === 1 ? 6 : 8
    return `<row${attributes}>${makeCell(`A${rowNumber}`, valueA, styleA)}${makeCell(`B${rowNumber}`, isSection ? '' : cells[1], styleB)}</row>`
  }).join('')
  const lastRow = bodyRows.length
  return `<?xml version="1.0" encoding="UTF-8" standalone="yes"?><worksheet xmlns="${XML_NS}" xmlns:r="${REL_NS}"><sheetPr><pageSetUpPr fitToPage="1"/></sheetPr><dimension ref="A1:B${lastRow}"/><sheetViews><sheetView showGridLines="0" workbookViewId="0"><pane ySplit="5" topLeftCell="A6" activePane="bottomLeft" state="frozen"/><selection pane="bottomLeft" activeCell="A6" sqref="A6"/></sheetView></sheetViews><sheetFormatPr defaultRowHeight="18"/><cols><col min="1" max="1" width="31" customWidth="1"/><col min="2" max="2" width="78" customWidth="1"/></cols><sheetData>${rowsXml}</sheetData><autoFilter ref="A5:B${lastRow}"/><mergeCells count="1"><mergeCell ref="A1:B1"/></mergeCells><pageMargins left="0.3" right="0.3" top="0.5" bottom="0.5" header="0.2" footer="0.2"/><pageSetup paperSize="9" orientation="landscape" fitToWidth="1" fitToHeight="0"/></worksheet>`
}

const stylesXml = `<?xml version="1.0" encoding="UTF-8" standalone="yes"?><styleSheet xmlns="${XML_NS}"><fonts count="4"><font><sz val="11"/><color rgb="FF24364B"/><name val="Aptos"/><family val="2"/></font><font><b/><sz val="16"/><color rgb="FF17458F"/><name val="Aptos Display"/><family val="2"/></font><font><b/><sz val="11"/><color rgb="FFFFFFFF"/><name val="Aptos"/><family val="2"/></font><font><b/><sz val="10"/><color rgb="FF365579"/><name val="Aptos"/><family val="2"/></font></fonts><fills count="5"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill><fill><patternFill patternType="solid"><fgColor rgb="FF2864EC"/><bgColor indexed="64"/></patternFill></fill><fill><patternFill patternType="solid"><fgColor rgb="FFEAF2FF"/><bgColor indexed="64"/></patternFill></fill><fill><patternFill patternType="solid"><fgColor rgb="FFF7F9FC"/><bgColor indexed="64"/></patternFill></fill></fills><borders count="2"><border><left/><right/><top/><bottom/><diagonal/></border><border><left style="thin"><color rgb="FFE2EAF3"/></left><right style="thin"><color rgb="FFE2EAF3"/></right><top style="thin"><color rgb="FFE2EAF3"/></top><bottom style="thin"><color rgb="FFE2EAF3"/></bottom><diagonal/></border></borders><cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs><cellXfs count="10"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/><xf numFmtId="0" fontId="1" fillId="3" borderId="1" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment vertical="center"/></xf><xf numFmtId="0" fontId="3" fillId="3" borderId="1" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment vertical="center"/></xf><xf numFmtId="0" fontId="0" fillId="3" borderId="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment vertical="center" wrapText="1"/></xf><xf numFmtId="0" fontId="2" fillId="2" borderId="1" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="left" vertical="center"/></xf><xf numFmtId="0" fontId="3" fillId="3" borderId="1" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment vertical="top" wrapText="1"/></xf><xf numFmtId="0" fontId="0" fillId="3" borderId="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment vertical="top" wrapText="1"/></xf><xf numFmtId="0" fontId="3" fillId="4" borderId="1" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment vertical="top" wrapText="1"/></xf><xf numFmtId="0" fontId="0" fillId="4" borderId="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment vertical="top" wrapText="1"/></xf><xf numFmtId="0" fontId="1" fillId="3" borderId="1" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment vertical="center"/></xf></cellXfs><cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles><dxfs count="0"/><tableStyles count="0" defaultTableStyle="TableStyleMedium2" defaultPivotStyle="PivotStyleMedium4"/></styleSheet>`

const contentTypesXml = (count) => `<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/><Override PartName="/docProps/core.xml" ContentType="application/vnd.openxmlformats-package.core-properties+xml"/><Override PartName="/docProps/app.xml" ContentType="application/vnd.openxmlformats-officedocument.extended-properties+xml"/>${Array.from({ length: count }, (_, index) => `<Override PartName="/xl/worksheets/sheet${index + 1}.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>`).join('')}</Types>`

const packageFiles = (sheets, info) => {
  const sheetLinks = sheets.map((_, index) => `<Relationship Id="rId${index + 1}" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet${index + 1}.xml"/>`).join('')
  const stylesLink = `<Relationship Id="rId${sheets.length + 1}" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>`
  const escapedNames = sheets.map((sheet, index) => `<sheet name="${escapeXml(sheet.name)}" sheetId="${index + 1}" r:id="rId${index + 1}"/>`).join('')
  const sheetFiles = sheets.map((sheet, index) => [`xl/worksheets/sheet${index + 1}.xml`, worksheetXml(sheet, info)])
  return [
    ['[Content_Types].xml', contentTypesXml(sheets.length)],
    ['_rels/.rels', `<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="${DOC_REL_NS}"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/><Relationship Id="rId2" Type="http://schemas.openxmlformats.org/package/2006/relationships/metadata/core-properties" Target="docProps/core.xml"/><Relationship Id="rId3" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/extended-properties" Target="docProps/app.xml"/></Relationships>`],
    ['docProps/core.xml', `<?xml version="1.0" encoding="UTF-8" standalone="yes"?><cp:coreProperties xmlns:cp="http://schemas.openxmlformats.org/package/2006/metadata/core-properties" xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:dcterms="http://purl.org/dc/terms/" xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"><dc:title>Staff Personnel Profile</dc:title><dc:subject>${escapeXml(info.fullName)}</dc:subject><dc:creator>Personnel Portal</dc:creator><dcterms:created xsi:type="dcterms:W3CDTF">${new Date().toISOString()}</dcterms:created></cp:coreProperties>`],
    ['docProps/app.xml', `<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Properties xmlns="http://schemas.openxmlformats.org/officeDocument/2006/extended-properties" xmlns:vt="http://schemas.openxmlformats.org/officeDocument/2006/docPropsVTypes"><Application>Personnel Portal</Application><TitlesOfParts><vt:vector size="${sheets.length}" baseType="lpstr">${sheets.map((sheet) => `<vt:lpstr>${escapeXml(sheet.name)}</vt:lpstr>`).join('')}</vt:vector></TitlesOfParts></Properties>`],
    ['xl/workbook.xml', `<?xml version="1.0" encoding="UTF-8" standalone="yes"?><workbook xmlns="${XML_NS}" xmlns:r="${REL_NS}"><bookViews><workbookView activeTab="0"/></bookViews><sheets>${escapedNames}</sheets><calcPr calcId="191029"/></workbook>`],
    ['xl/_rels/workbook.xml.rels', `<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="${DOC_REL_NS}">${sheetLinks}${stylesLink}</Relationships>`],
    ['xl/styles.xml', stylesXml],
    ...sheetFiles,
  ]
}

const crc32 = (bytes) => {
  let crc = 0xffffffff
  for (const byte of bytes) {
    crc ^= byte
    for (let bit = 0; bit < 8; bit += 1) crc = (crc >>> 1) ^ (crc & 1 ? 0xedb88320 : 0)
  }
  return (crc ^ 0xffffffff) >>> 0
}
const zipStored = (files) => {
  const encoder = new TextEncoder()
  const locals = []
  const centrals = []
  let localOffset = 0
  const dosDate = ((new Date().getFullYear() - 1980) << 9) | ((new Date().getMonth() + 1) << 5) | new Date().getDate()
  const dosTime = (new Date().getHours() << 11) | (new Date().getMinutes() << 5) | Math.floor(new Date().getSeconds() / 2)
  const header = (length) => new Uint8Array(length)
  const append16 = (view, offset, value) => view.setUint16(offset, value, true)
  const append32 = (view, offset, value) => view.setUint32(offset, value >>> 0, true)
  for (const [path, content] of files) {
    const name = encoder.encode(path)
    const data = encoder.encode(content)
    const crc = crc32(data)
    const local = header(30 + name.length)
    const localView = new DataView(local.buffer)
    append32(localView, 0, 0x04034b50); append16(localView, 4, 20); append16(localView, 6, 0x0800); append16(localView, 8, 0)
    append16(localView, 10, dosTime); append16(localView, 12, dosDate); append32(localView, 14, crc); append32(localView, 18, data.length); append32(localView, 22, data.length)
    append16(localView, 26, name.length); append16(localView, 28, 0); local.set(name, 30)
    locals.push(local, data)
    const central = header(46 + name.length)
    const centralView = new DataView(central.buffer)
    append32(centralView, 0, 0x02014b50); append16(centralView, 4, 20); append16(centralView, 6, 20); append16(centralView, 8, 0x0800); append16(centralView, 10, 0)
    append16(centralView, 12, dosTime); append16(centralView, 14, dosDate); append32(centralView, 16, crc); append32(centralView, 20, data.length); append32(centralView, 24, data.length)
    append16(centralView, 28, name.length); append16(centralView, 30, 0); append16(centralView, 32, 0); append16(centralView, 34, 0); append16(centralView, 36, 0); append32(centralView, 38, 0); append32(centralView, 42, localOffset); central.set(name, 46)
    centrals.push(central)
    localOffset += local.length + data.length
  }
  const centralSize = centrals.reduce((size, part) => size + part.length, 0)
  const end = header(22)
  const endView = new DataView(end.buffer)
  append32(endView, 0, 0x06054b50); append16(endView, 4, 0); append16(endView, 6, 0); append16(endView, 8, files.length); append16(endView, 10, files.length); append32(endView, 12, centralSize); append32(endView, 16, localOffset); append16(endView, 20, 0)
  return new Blob([...locals, ...centrals, end], { type: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' })
}

export const createStyledXlsx = (sheets, info) => zipStored(packageFiles(sheets, info))
