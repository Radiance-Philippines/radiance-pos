/*
 * The lists' "Export data" menu (modules/table): JSON, XML, CSV, TXT, SQL, MS-Excel and PDF of what the table shows,
 * the page on screen with the columns shown, made in the browser.
 *
 * The files are what bootstrap-table's export extension (1.18.3) makes with exportDataType 'basic' (the rows on the
 * page), exportTypes ['json', 'xml', 'csv', 'txt', 'sql', 'excel', 'pdf'] and exportOptions {fileName: the resource's
 * last part: customers, items, item_kits...}; tableExport.jquery.plugin 1.10.22 writes the file and FileSaver saves it.
 * Those exportOptions replace the extension's default ones, so there is no onCellHtmlData and the plugin reads every
 * cell itself. This file is the plugin's algorithm for those seven types, without jQuery, on the same table:
 * - the table as bootstrap-table hands it over: the select box column taken out (stateField), the columns the person
 *   hid left out, the untitled action columns kept (an empty heading), an empty table's message as one cell spanning
 *   every column;
 * - a cell's text as the plugin reads it: text and elements give their text, trimmed line by line, a <br> a line
 *   break; a link at the top of the cell gives its inner HTML as it is, so an icon link writes
 *   <span class="glyphicon glyphicon-edit"></span>; an input its value; a select its chosen option;
 * - CSV and TXT: comma, a cell quoted when it has a comma, a space or a line break, quotes doubled, a cell starting
 *   with = + - @ prefixed with ' (a negative number too), "\n" between lines and after the last; no BOM (FileSaver
 *   adds none in Chrome); SQL: one INSERT INTO `Table`; JSON: {"header": [[...]], "data": [{heading: value}]}, figures
 *   that read as numbers once their commas go become numbers; XML: <tabledata>, nothing escaped; MS-Excel: the
 *   Excel 2000 HTML sheet "Table" (.xls); PDF: jsPDF 1.3.5 and jsPDF-AutoTable 2.0.17 (public/js/lib, loaded the
 *   first time a PDF is asked for) with the plugin's settings and drawing hooks: A4 portrait, 8 pt, the dark blue
 *   heading, cut to fit. jsPDF's built-in fonts have no ₱, so it prints as ±.
 * The cells' HTML is parsed in a <template> (inert: no image loads, no script, no event handler). The plugin re-parsed
 * the cells' decoded text with jQuery in the page, so a name typed as <img src=x onerror=...> ran on export there;
 * the file comes out the same here without that.
 * Ported from tableExport.jquery.plugin 1.10.22, MIT, Copyright (c) 2015-2021 hhurz (public/license/tableexport.license).
 */

// ---------------------------------------------------------------- types
/** A cell as bootstrap-table hands it over: the cell on the page (null: a column the row has no cell for), its HTML, its
 * spans (0: none) */
interface Cell { el: HTMLTableCellElement | null; html: string; colspan: number; rowspan: number }
/** The list as the files read it: the heading row and the rows, one Cell per shown column */
interface Model { root: Element; grid: HTMLTableElement; name: string; head: Cell[][]; body: Cell[][] }
/** A span seen so far (ForEachVisibleCell's ranges): its start and end row (r) and column (c) */
interface Span { s: { r: number; c: number }; e: { r: number; c: number } }
interface SpanState { ranges: Span[] }
type Writer = (m: Model, type: RposExportType) => string;

/** getCellStyles' look of a cell (an empty one for a column a span covers; hidden: the filler columns) */
interface PdfStyle { align?: string; bcolor?: number[]; color?: number[]; fstyle?: string; hidden?: boolean }
interface PdfRect { width: number; height: number }
/** A div drawn as a box, an image as an image, each with what it holds (elementsOf) */
interface PdfBox { bcolor: number[]; lcolor: number[]; lwidth: number; left: number; top: number; width: number; height: number }
interface PdfImg { src: string; width: number; height: number }
interface PdfElement { div: PdfBox | null; img: PdfImg | null; children: PdfElement[] }
/** A child node of a cell as drawAutotableText walks it (textTags) */
interface PdfTag { txt: string; br: boolean; b: boolean; i: boolean }
/**
 * A cell's options for the drawing hooks (the plugin's teCells): its look, spans and box, a body cell's elements and
 * text nodes. The copy for a column a span covers is the cell before it with colspan -1 (just {colspan: -1} at a row's
 * start), so all may be missing.
 */
interface PdfCell { style?: PdfStyle; colspan?: number; rowspan?: number; rect?: PdfRect; elements?: PdfElement[]; tags?: PdfTag[] }
/** A heading cell, which becomes an AutoTable column (teOptions.columns): also its title, key and row; a filler
 * column (a body row longer than the heading) is only {title: '', key, style: {hidden: true}} */
interface PdfColumn extends PdfCell { style: PdfStyle; title?: string | number; key?: number; rowIndex?: number }
/** A body cell: its text and its options (null for a column a span covers) */
interface PdfBodyCell { text: string | number; obj: PdfCell | null }
/** The image as fetched (url) and as drawn (src: a PNG data URL once it is on a canvas) */
interface PdfImageFile { url: string; src: string }
/** The plugin's teOptions for the PDF */
interface TeOptions {
    images: { [hash: string]: PdfImageFile | undefined };
    columns: PdfColumn[];
    rows: (string | number)[][];
    teCells: { [at: string]: PdfCell | undefined };
    wScaleFactor: number;
    hScaleFactor: number;
    doc?: JsPdfDoc;
    heightRatio?: number;
}

// jsPDF 1.3.5 and jsPDF-AutoTable 2.0.17 (public/js/lib) ship no types: what writePdf calls of them
interface JsPdfDoc {
    internal: { getFontSize(): number };
    addImage(data: string, x: number, y: number, width: number, height: number): JsPdfDoc;
    /** one number (grey) or three (RGB) */
    setDrawColor(...channels: number[]): JsPdfDoc;
    setFillColor(...channels: number[]): JsPdfDoc;
    setLineWidth(width: number): JsPdfDoc;
    /** style: 'S', 'F', 'FD'... */
    rect(x: number, y: number, width: number, height: number, style: string): JsPdfDoc;
    setFontType(style: string): JsPdfDoc;
    getStringUnitWidth(text: string): number;
    output(type: 'blob'): Blob;
    autoTable(columns: PdfColumn[], rows: (string | number)[][], options: AtOptions): JsPdfDoc;
    autoTableText(text: string | string[], x: number, y: number, styles: { halign?: string; valign?: string }): void;
}
interface JsPdfStatic {
    new (orientation: string, unit: string, format: string): JsPdfDoc;
    API: { autoTable?: JsPdfDoc['autoTable'] };
}
/** AutoTable's styles as its hooks get them (a cell's, a row's) */
interface AtStyles { halign?: string; valign: string; rowHeight: number; fontSize: number; fillStyle: string }
/** AutoTable's style settings (styles, headerStyles, alternateRowStyles) */
interface AtStyleOptions {
    cellPadding?: number; rowHeight?: number; fontSize?: number; fillColor?: number | number[]; textColor?: number | number[];
    fontStyle?: string; overflow?: string; halign?: string; valign?: string;
}
interface AtCell {
    x: number; y: number; width: number; height: number; contentWidth: number;
    /** the lines once the cell is made (a string before) */
    text: string | string[];
    textPos: { x: number; y: number };
    styles: AtStyles;
}
/** dataKey: the column's key (PdfColumn.key) */
interface AtColumn { dataKey: number; width: number }
interface AtRow { index: number; height: number; styles: AtStyles }
/** The heading row: its raw is the columns given */
interface AtHeaderRow extends AtRow { raw: PdfColumn[] }
interface AtTable { columns: AtColumn[]; rows: AtRow[]; headerRow: AtRow; height: number }
interface AtOptions {
    styles: AtStyleOptions;
    headerStyles: AtStyleOptions;
    alternateRowStyles: AtStyleOptions;
    margin: { left: number; right: number; top: number; bottom: number };
    beforePageContent: (data: { table: AtTable; pageCount: number }) => void;
    createdHeaderCell: (cell: AtCell, data: { row: AtHeaderRow; column: AtColumn }) => void;
    createdCell: (cell: AtCell, data: { row: AtRow; column: AtColumn }) => void;
    /** false: AutoTable does not draw the cell (the hook has) */
    drawHeaderCell: (cell: AtCell, data: AtDrawData) => boolean;
    drawCell: (cell: AtCell, data: AtDrawData) => boolean;
}
interface AtDrawData { table: AtTable; row: AtRow; column: AtColumn }
/** jsPDF sets window.jsPDF once it has loaded (loadLibs) */
declare var window: Window & typeof globalThis & { jsPDF?: JsPdfStatic };

(function () {
    'use strict';

    var each = function <T>(list: ArrayLike<T>, fn: (item: T) => void) { Array.prototype.forEach.call(list, fn); };

    // saveToFile's type and charset, and the file's extension
    var FILES: Record<RposExportType, [string, string]> = {
        json: ['json', 'application/json;charset=utf-8'],
        xml: ['xml', 'application/xml;charset=utf-8'],
        csv: ['csv', 'text/csv;charset=utf-8'],
        txt: ['txt', 'text/plain;charset=utf-8'],
        sql: ['sql', 'application/sql;charset=utf-8'],
        excel: ['xls', 'application/vnd.ms-excel;charset='],
        pdf: ['pdf', 'application/pdf']
    };

    var script = document.currentScript;
    var LIBS = script ? [script.getAttribute('data-jspdf'), script.getAttribute('data-autotable')] : [];

    // ---------------------------------------------------------------- jQuery 2.1.4's helpers the plugin relies on
    var jqTrim = function (text: string) { return text == null ? '' : (text + '').replace(/^[\s\uFEFF\xA0]+|[\s\uFEFF\xA0]+$/g, ''); };
    // a string: its '-' makes it a number, as in jQuery
    var isNumeric = function (obj: string) { return !Array.isArray(obj) && ((obj as unknown as number) - parseFloat(obj) + 1) >= 0; };
    // Sizzle.getText: an element's textContent, a text node's value, nothing for a comment
    var getText = function (node: Node) {
        var type = node.nodeType;
        if (type === 1 || type === 9 || type === 11) { return node.textContent; }
        if (type === 3 || type === 4) { return node.nodeValue; }
        return '';
    };
    var isTag = function <K extends keyof HTMLElementTagNameMap>(node: Node, name: K): node is HTMLElementTagNameMap[K] { return node.nodeType === 1 && node.nodeName.toLowerCase() === name; };

    // ---------------------------------------------------------------- the plugin's own helpers
    var escapeRegExp = function (string: string) { return string == null ? '' : string.toString().replace(/([.*+?^=!:${}()|\[\]\/\\])/g, '\\$1'); };
    var replaceAll = function (string: string, find: string, replace: string) { return string == null ? '' : string.toString().replace(new RegExp(escapeRegExp(find), 'g'), replace); };
    var trimLeft = function (string: string) { return string == null ? '' : string.toString().replace(/^\s+/, ''); };
    var trimRight = function (string: string) { return string == null ? '' : string.toString().replace(/\s+$/, ''); };
    var parseNumber = function (value: string) {
        value = value || '0';
        value = replaceAll(value, ',', '');
        return typeof value === 'number' || isNumeric(value) !== false ? value : false;
    };
    var preventInjection = function (str: string) {
        return str.length > 0 && '=+-@'.indexOf(str.charAt(0)) >= 0 ? '\'' + str : str;
    };
    var strHashCode = function (str: string) {
        var hash = 0;
        for (var i = 0; i < str.length; i++) {
            hash = ((hash << 5) - hash) + str.charCodeAt(i);
            hash |= 0;
        }
        return hash;
    };

    // HTML parsed where nothing in it can run or load (jQuery.parseHTML / .html() parsed in the page)
    var parse = function (html: string) {
        var template = document.createElement('template');
        template.innerHTML = html;
        return template.content;
    };

    // jQuery.parseHTML(html): the top-level nodes, scripts taken out
    var topNodes = function (html: string): Node[] {
        var content = parse(html);
        each(content.querySelectorAll('script'), function (s) { s.parentNode!.removeChild(s); });
        return Array.prototype.slice.call(content.childNodes);
    };

    // An item's picture link: <a class="rollover" href><img src></a>, its <img> also carrying its size and lazy
    // loading; the file gets a plain <img src="...">
    var pictureHtml = function (link: HTMLAnchorElement) {
        var copy = link.cloneNode(true) as HTMLAnchorElement;
        each(copy.querySelectorAll('img'), function (img) {
            each(Array.prototype.slice.call(img.attributes) as Attr[], function (attribute) {
                if (attribute.name !== 'src') { img.removeAttribute(attribute.name); }
            });
        });
        return copy.innerHTML;
    };

    // ---------------------------------------------------------------- the table bootstrap-table hands over
    // A cell: el (the cell on the page), html (its HTML), colspan, rowspan
    // no span attribute: parseInt(null) is NaN, so 0
    var cellOf = function (el: HTMLTableCellElement | null, colspan?: number): Cell {
        return {
            el: el,
            html: el ? el.innerHTML : '',
            colspan: colspan !== undefined ? colspan : (el ? parseInt((el.getAttribute('data-tableexport-colspan') || el.getAttribute('colspan')) as string, 10) || 0 : 0),
            rowspan: el ? parseInt((el.getAttribute('data-tableexport-rowspan') || el.getAttribute('rowspan')) as string, 10) || 0 : 0
        };
    };

    var model = function (root: Element): Model {
        var grid = root.querySelector<HTMLTableElement>('[data-rpos-grid]')!;
        var hidden: { [field: string]: boolean } = {};
        each(root.querySelectorAll<HTMLInputElement>('.columns .keep-open input[data-field]'), function (box) {
            if (!box.checked) { hidden[box.getAttribute('data-field')!] = true; }
        });
        var heads: HTMLTableCellElement[] = [];
        // every heading has its data-field (Table_list)
        each(grid.tHead!.rows[0].cells, function (th) {
            var field = th.getAttribute('data-field')!;
            if (field === 'checkbox' || th.classList.contains('bs-checkbox') || hidden[field]) { return; }
            heads.push(th);
        });
        var fields = heads.map(function (th) { return th.getAttribute('data-field')!; });
        var body: Cell[][] = [];
        each(grid.tBodies[0].rows, function (tr) {
            if (tr.classList.contains('no-records-found')) {
                // bootstrap-table's message row spans the columns it shows
                body.push([cellOf(tr.cells[0], fields.length)]);
                return;
            }
            var byField: { [field: string]: HTMLTableCellElement | undefined } = {};
            each(tr.cells, function (td) {
                var field = td.getAttribute('data-col');
                if (field !== null) { byField[field] = td; }
            });
            body.push(fields.map(function (field) { return cellOf(byField[field] || null); }));
        });
        var group = root.querySelector('.export[data-rpos-export-name]');
        return {
            root: root,
            grid: grid,
            name: (group && group.getAttribute('data-rpos-export-name')) || 'tableExport',
            head: [heads.map(function (th) { return cellOf(th); })],
            body: body
        };
    };

    // ---------------------------------------------------------------- tableExport's parseString
    // a JSON file's figure comes back as a number
    var parseString = function (cell: Cell | null, type: string) {
        var result: string | number = '';
        if (cell === null) { return result; }
        var htmlData = cell.html;
        if (htmlData !== '') {
            var nodes = topNodes(htmlData);
            var inputs = cell.el ? cell.el.querySelectorAll('input') : [];
            var chosen = cell.el ? cell.el.querySelectorAll('select option:checked') : [];
            var inputidx = 0;
            var selectidx = 0;
            var inDetail = !!(cell.el && cell.el.parentElement && cell.el.parentElement.closest('.detail-view'));
            htmlData = '';
            nodes.forEach(function (node) {
                if (isTag(node, 'input')) {
                    var input = inputs[inputidx++];
                    htmlData += input ? input.value : undefined;
                } else if (isTag(node, 'select')) {
                    var option = chosen[selectidx++];
                    htmlData += option ? option.textContent : '';
                } else if (isTag(node, 'br')) {
                    htmlData += '<br>';
                } else {
                    if (node.nodeType !== 1) {
                        htmlData += getText(node);
                    } else if (!(node as Element).classList.contains('fht-cell') && !(node as Element).classList.contains('filterControl') && !(node as Element).classList.contains('rpos-export-skip') && !inDetail) {
                        // rpos-export-skip: a mark on the screen only, not the record's value (the "VAT-exempt by law?" chip, #101)
                        htmlData += isTag(node, 'a') && node.classList.contains('rollover') ? pictureHtml(node) : (node as Element).innerHTML;
                    }
                    if (isTag(node, 'a')) {
                        // htmlHyperlink 'content': the link's HTML as it is
                        result += htmlData;
                        htmlData = '';
                    }
                }
            });
        }
        if (htmlData && htmlData !== '') {
            // the gathered HTML read again as HTML ($('<div/>').html(text).contents().text()): line breaks kept apart
            var text = '';
            getText(parse(htmlData.replace(/\n/g, '\u2028').replace(/(<\s*br([^>]*)>)/gi, '\u2060')))!.split('\u2028').forEach(function (v, i) {
                if (i > 0) { text += ' '; }
                v = trimLeft(v);
                text += trimRight(v);
            });
            text.split('\u2060').forEach(function (v, i) {
                if (i > 0) { result += '\n'; }
                v = trimLeft(v);
                v = trimRight(v);
                result += v.replace(/\u00AD/g, '');
            });
            result = result.replace(/\u00A0/g, ' ');
            if (type === 'json') {
                var number = parseNumber(result);
                if (number !== false) { result = Number(number); }
            }
        }
        return result;
    };

    // ---------------------------------------------------------------- tableExport's ForEachVisibleCell
    // every cell, a null for each column a span covers; state.ranges are the spans seen so far
    var forEachCell = function (cells: Cell[], rowIndex: number, state: SpanState, callback: (cell: Cell | null, rowIndex: number, colIndex: number) => void) {
        var colCount = 0;
        var c: number;
        var skip = function (range: Span, strict: boolean) {
            if ((strict ? rowIndex > range.s.r : rowIndex >= range.s.r) && rowIndex <= range.e.r && colCount >= range.s.c && colCount <= range.e.c) {
                for (c = 0; c <= range.e.c - range.s.c; ++c) { callback(null, rowIndex, colCount++); }
            }
        };
        cells.forEach(function (cell) {
            var colspan = cell.colspan;
            var rowspan = cell.rowspan;
            state.ranges.forEach(function (range) { skip(range, true); });
            if (rowspan || colspan) {
                rowspan = rowspan || 1;
                colspan = colspan || 1;
                state.ranges.push({ s: { r: rowIndex, c: colCount }, e: { r: rowIndex + rowspan - 1, c: colCount + colspan - 1 } });
            }
            callback(cell, rowIndex, colCount++);
            if (colspan > 1) {
                for (c = 0; c < colspan - 1; ++c) { callback(null, rowIndex, colCount++); }
            }
        });
        state.ranges.forEach(function (range) { skip(range, false); });
    };

    // ---------------------------------------------------------------- the writers
    var writeCsv = function (m: Model, type: RposExportType) {
        var state: SpanState = { ranges: [] };
        var csvData = '';
        var rowIndex = 0;
        var csvString = function (cell: Cell | null) {
            var result = '';
            if (cell !== null) {
                var dataString = parseString(cell, type);
                var csvValue = (dataString === null || dataString === '') ? '' : dataString.toString();
                result = preventInjection(csvValue);
                result = replaceAll(result, '"', '""');
                if (result.indexOf(',') >= 0 || /[\r\n ]/g.test(result)) { result = '"' + result + '"'; }
            }
            return result;
        };
        var collect = function (rows: Cell[][]) {
            rows.forEach(function (cells) {
                var trData = '';
                forEachCell(cells, rowIndex, state, function (cell) { trData += csvString(cell) + ','; });
                trData = jqTrim(trData).substring(0, trData.length - 1);
                if (trData.length > 0) {
                    if (csvData.length > 0) { csvData += '\n'; }
                    csvData += trData;
                }
                rowIndex++;
            });
        };
        collect(m.head);
        collect(m.body);
        return csvData + '\n';
    };

    var writeSql = function (m: Model) {
        var state: SpanState = { ranges: [] };
        var rowIndex = 0;
        var tdData = 'INSERT INTO `Table` (';
        m.head.forEach(function (cells) {
            forEachCell(cells, rowIndex, state, function (cell) {
                var colName = parseString(cell, 'sql') as string || ''; // only JSON's figures are numbers
                if (colName.indexOf('`') > -1) { colName = replaceAll(colName.toString(), '`', '``'); }
                tdData += '`' + colName + '`,';
            });
            rowIndex++;
            tdData = jqTrim(tdData).substring(0, tdData.length - 1);
        });
        tdData += ') VALUES ';
        m.body.forEach(function (cells) {
            var trData = '';
            forEachCell(cells, rowIndex, state, function (cell) {
                var dataString = parseString(cell, 'sql') as string || '';
                if (dataString.indexOf('\'') > -1) { dataString = replaceAll(dataString.toString(), '\'', '\'\''); }
                trData += '\'' + dataString + '\',';
            });
            if (trData.length > 3) {
                tdData += '(' + trData;
                tdData = jqTrim(tdData).substring(0, tdData.length - 1);
                tdData += '),';
            }
            rowIndex++;
        });
        tdData = jqTrim(tdData).substring(0, tdData.length - 1);
        return tdData + ';';
    };

    var writeJson = function (m: Model) {
        var state: SpanState = { ranges: [] };
        var rowIndex = 0;
        var header: (string | number)[][] = [];
        m.head.forEach(function (cells) {
            var line: (string | number)[] = [];
            forEachCell(cells, rowIndex, state, function (cell) { line.push(parseString(cell, 'json')); });
            header.push(line);
        });
        var data: { [heading: string]: string | number }[] = [];
        m.body.forEach(function (cells) {
            var object: { [heading: string]: string | number } = {};
            var colIndex = 0;
            var any = false;
            forEachCell(cells, rowIndex, state, function (cell) {
                object[header.length ? header[header.length - 1][colIndex] : colIndex] = parseString(cell, 'json');
                any = true;
                colIndex++;
            });
            if (any) { data.push(object); }
            rowIndex++;
        });
        return JSON.stringify({ header: header, data: data });
    };

    var writeXml = function (m: Model) {
        var state: SpanState = { ranges: [] };
        var rowIndex = 0;
        var xml = '<?xml version="1.0" encoding="utf-8"?><tabledata><fields>';
        m.head.forEach(function (cells) {
            forEachCell(cells, rowIndex, state, function (cell) { xml += '<field>' + parseString(cell, 'xml') + '</field>'; });
            rowIndex++;
        });
        xml += '</fields><data>';
        var rowCount = 1;
        m.body.forEach(function (cells) {
            var colCount = 1;
            var trData = '';
            forEachCell(cells, rowIndex, state, function (cell) {
                trData += '<column-' + colCount + '>' + parseString(cell, 'xml') + '</column-' + colCount + '>';
                colCount++;
            });
            if (trData.length > 0 && trData !== '<column-1></column-1>') {
                xml += '<row id="' + rowCount + '">' + trData + '</row>';
                rowCount++;
            }
            rowIndex++;
        });
        return xml + '</data></tabledata>';
    };

    var spans = function (cell: Cell) {
        return (cell.colspan > 0 ? ' colspan="' + cell.colspan + '"' : '') + (cell.rowspan > 0 ? ' rowspan="' + cell.rowspan + '"' : '');
    };

    var writeExcel = function (m: Model) {
        var state: SpanState = { ranges: [] };
        var rowIndex = 0;
        var docData = '<table><thead>';
        m.head.forEach(function (cells) {
            var trData = '';
            forEachCell(cells, rowIndex, state, function (cell) {
                if (cell !== null) { trData += '<th' + spans(cell) + '>' + parseString(cell, 'excel') + '</th>'; }
            });
            if (trData.length > 0) { docData += '<tr>' + trData + '</tr>'; }
            rowIndex++;
        });
        docData += '</thead><tbody>';
        m.body.forEach(function (cells) {
            var trData = '';
            forEachCell(cells, rowIndex, state, function (cell) {
                if (cell !== null) {
                    var tdvalue = parseString(cell, 'excel');
                    if (typeof tdvalue === 'string' && tdvalue !== '') {
                        tdvalue = preventInjection(tdvalue);
                        tdvalue = tdvalue.replace(/\n/g, '<br>');
                    }
                    trData += '<td' + spans(cell) + '>' + tdvalue + '</td>';
                }
            });
            if (trData.length > 0) { docData += '<tr>' + trData + '</tr>'; }
            rowIndex++;
        });
        docData += '</tbody></table>';
        // mso: worksheet "Table" (no caption), a4 portrait
        return '<html xmlns:o="urn:schemas-microsoft-com:office:office" xmlns:x="urn:schemas-microsoft-com:office:excel" xmlns="http://www.w3.org/TR/REC-html40">'
            + '<meta http-equiv="content-type" content="application/vnd.ms-excel; charset=UTF-8">'
            + '<head><!--[if gte mso 9]><xml><x:ExcelWorkbook><x:ExcelWorksheets><x:ExcelWorksheet><x:Name>Table</x:Name>'
            + '<x:WorksheetOptions><x:DisplayGridlines/></x:WorksheetOptions></x:ExcelWorksheet></x:ExcelWorksheets></x:ExcelWorkbook></xml><![endif]-->'
            + '<style>@page { size:portrait; mso-page-orientation:portrait; }'
            + '@page Section1 {size:595.28pt 841.89pt; margin:1.0in 1.25in 1.0in 1.25in;mso-header-margin:.5in;mso-footer-margin:.5in;mso-paper-source:0;}'
            + 'div.Section1 {page:Section1;}'
            + '@page Section2 {size:841.89pt 595.28pt;mso-page-orientation:portrait;margin:1.25in 1.0in 1.25in 1.0in;mso-header-margin:.5in;mso-footer-margin:.5in;mso-paper-source:0;}'
            + 'div.Section2 {page:Section2;}br {mso-data-placement:same-cell;}</style>'
            + '</head><body><div class="Section1">' + docData + '</div></body></html>';
    };

    // ---------------------------------------------------------------- PDF
    var FONT_ROW_RATIO = 1.15;
    var PX2PT = 0.264583 * 72 / 25.4;

    // jsPDF, then its AutoTable plugin, once (the layout names the files: data-jspdf, data-autotable)
    var loaded: Promise<unknown> | null = null;
    var loadLibs = function () {
        if (window.jsPDF && window.jsPDF.API && window.jsPDF.API.autoTable) { return Promise.resolve(); }
        if (!loaded) {
            // each one after the one before (the plugin needs jsPDF), resolved with its load event
            loaded = LIBS.reduce<Promise<unknown>>(function (chain, src) {
                return chain.then(function () {
                    return new Promise<Event>(function (resolve, reject) {
                        if (!src) { reject(new Error('radiance-pos: the PDF libraries are not named')); return; }
                        var tag = document.createElement('script');
                        tag.src = src;
                        tag.onload = resolve;
                        tag.onerror = function () { reject(new Error('radiance-pos: could not load ' + src)); };
                        document.head.appendChild(tag);
                    });
                });
            }, Promise.resolve()).catch(function (error: unknown) {
                loaded = null;
                throw error;
            });
        }
        return loaded;
    };

    var rgb2array = function (rgb: string, fallback: number[]) {
        var bits = /^rgb\((\d{1,3}),\s*(\d{1,3}),\s*(\d{1,3})\)$/.exec(rgb);
        return bits ? [parseInt(bits[1], 10), parseInt(bits[2], 10), parseInt(bits[3], 10)] : fallback;
    };

    // getPropertyUnitValue(el, prop, 'pt'): the CSS length's number, converted to points against the parent
    var unitValue = function (el: Element, prop: string) {
        var numeric = getComputedStyle(el).getPropertyValue(prop).match(/\d+/);
        if (numeric === null) { return 0; }
        var temp = document.createElement('div');
        temp.style.overflow = 'hidden';
        temp.style.visibility = 'hidden';
        el.parentElement!.appendChild(temp);
        temp.style.width = '100pt';
        var factor = 100 / temp.offsetWidth;
        el.parentElement!.removeChild(temp);
        return (numeric[0] as unknown as number) * factor; // the digits: * makes them a number
    };

    // getCellStyles: alignment, colours, bold / italic, the box
    // only for a cell on the page (cell.el)
    var cellStyles = function (cell: Cell) {
        var style = getComputedStyle(cell.el!);
        var align = style.getPropertyValue('text-align');
        var weight = style.getPropertyValue('font-weight');
        var f = '';
        if (align === 'start') { align = style.getPropertyValue('direction') === 'rtl' ? 'right' : 'left'; }
        if ((weight as unknown as number) >= 700) { f = 'bold'; } // '700' >= 700: compared as numbers
        if (style.getPropertyValue('font-style') === 'italic') { f += 'italic'; }
        if (f === '') { f = 'normal'; }
        var r = cell.el!.getBoundingClientRect();
        return {
            style: { align: align, bcolor: rgb2array(style.getPropertyValue('background-color'), [255, 255, 255]), color: rgb2array(style.getPropertyValue('color'), [0, 0, 0]), fstyle: f },
            colspan: cell.colspan,
            rowspan: cell.rowspan,
            rect: { width: r.width, height: r.height }
        };
    };

    // what the drawing hooks read from a cell's child elements (divs are drawn as boxes, images as images)
    var elementsOf = function (el: Element): PdfElement[] {
        return Array.prototype.map.call(el.children, function (child: Element) {
            var item: PdfElement = { div: null, img: null, children: elementsOf(child) };
            var r = child.getBoundingClientRect();
            if (isTag(child, 'div')) {
                var style = getComputedStyle(child);
                item.div = {
                    bcolor: rgb2array(style.getPropertyValue('background-color'), [255, 255, 255]),
                    lcolor: rgb2array(style.getPropertyValue('border-top-color'), [0, 0, 0]),
                    lwidth: unitValue(child, 'border-top-width'),
                    left: child.offsetLeft, top: child.offsetTop, width: r.width, height: r.height
                };
            } else if (isTag(child, 'img')) {
                item.img = { src: child.src, width: r.width, height: r.height };
            }
            return item;
        }) as PdfElement[];
    };

    // the nodes drawAutotableText walks: every child node of the cell, with its text
    var textTags = function (el: Element) {
        // a text node has no innerText
        return Array.prototype.map.call(el.childNodes, function (node: ChildNode) {
            return { txt: (node as ChildNode & { innerText?: string }).innerText || node.textContent || '', br: isTag(node, 'br'), b: isTag(node, 'b'), i: isTag(node, 'i') };
        }) as PdfTag[];
    };

    // The table measured as the plugin met it: only the exported cells in it (bootstrap-table re-draws the table
    // without the select column, and without the hidden columns, so the first and last cells take the :first-child /
    // :last-child rules), the message spanning those columns, and on a phone a table rather than cards (bootstrap-table
    // turns its card view off for the export). Everything is put back before the browser paints.
    var measured = function <T>(m: Model, fn: () => T) {
        var grid = m.grid;
        var removed: [HTMLTableCellElement, HTMLTableRowElement, ChildNode | null][] = [];
        var keep = new Set<Element>();
        m.head.concat(m.body).forEach(function (cells) { cells.forEach(function (cell) { if (cell.el) { keep.add(cell.el); } }); });
        each(grid.querySelectorAll<HTMLTableRowElement>(':scope > thead > tr, :scope > tbody > tr'), function (tr) {
            each(Array.prototype.slice.call(tr.cells) as HTMLTableCellElement[], function (cell) {
                if (!keep.has(cell)) {
                    removed.push([cell, tr, cell.nextSibling]);
                    tr.removeChild(cell);
                }
            });
        });
        var message = grid.querySelector(':scope > tbody > tr.no-records-found > td');
        var span = message ? message.getAttribute('colspan') : null;
        if (message) { message.setAttribute('colspan', String(m.head[0].length)); }
        var cards = grid.tHead && getComputedStyle(grid.tHead).display === 'none';
        if (cards) { grid.removeAttribute('data-rpos-grid'); }
        try {
            return fn();
        } finally {
            if (cards) { grid.setAttribute('data-rpos-grid', ''); }
            if (message) { if (span === null) { message.removeAttribute('colspan'); } else { message.setAttribute('colspan', span); } }
            for (var i = removed.length - 1; i >= 0; i--) { removed[i][1].insertBefore(removed[i][0], removed[i][2]); }
        }
    };

    var writePdf = function (m: Model) {
        var teOptions: TeOptions = { images: {}, columns: [], rows: [], teCells: {}, wScaleFactor: 1, hScaleFactor: 1 };
        var heads: PdfColumn[][] = [];
        var cells: PdfBodyCell[][] = [];
        // the measurements, taken while the table is laid out for the export
        measured(m, function () {
            var state: SpanState = { ranges: [] };
            var rowIndex = 0;
            m.head.forEach(function (row) {
                var line: PdfColumn[] = [];
                forEachCell(row, rowIndex, state, function (cell) {
                    var obj: PdfColumn = cell !== null ? cellStyles(cell) : { style: {}, colspan: 0, rowspan: 0 };
                    obj.title = parseString(cell, 'pdf');
                    line.push(obj);
                });
                heads.push(line);
                rowIndex++;
            });
            m.body.forEach(function (row) {
                var line: PdfBodyCell[] = [];
                forEachCell(row, rowIndex, state, function (cell) {
                    if (cell !== null && cell.el) {
                        var obj: PdfCell = cellStyles(cell);
                        obj.elements = elementsOf(cell.el);
                        obj.tags = textTags(cell.el);
                        line.push({ text: parseString(cell, 'pdf'), obj: obj });
                    } else {
                        line.push({ text: parseString(cell, 'pdf'), obj: cell === null ? null : { style: { align: 'left' }, colspan: 0, rowspan: 0, rect: { width: 0, height: 0 }, elements: [], tags: [] } });
                    }
                });
                cells.push(line);
                rowIndex++;
            });
        });

        // collectImages: every <img> in a cell
        var collect = function (elements: PdfElement[]) {
            elements.forEach(function (item) {
                if (item.img) { teOptions.images[strHashCode(item.img.src)] = { url: item.img.src, src: item.img.src }; }
                collect(item.children);
            });
        };
        cells.forEach(function (line) { line.forEach(function (c) { if (c.obj) { collect(c.obj.elements!); } }); }); // every body cell's has them

        // loadImages: each one drawn onto a canvas, as a PNG
        var images = Object.keys(teOptions.images).map(function (id) {
            var image = teOptions.images[id]!;
            return new Promise<void>(function (resolve) {
                var img = new Image();
                img.crossOrigin = 'Anonymous';
                img.onerror = img.onload = function () {
                    if (img.complete && img.width + img.height) {
                        try {
                            var canvas = document.createElement('canvas');
                            canvas.width = img.width;
                            canvas.height = img.height;
                            canvas.getContext('2d')!.drawImage(img, 0, 0);
                            image.src = canvas.toDataURL('image/png');
                        } catch (e) {}
                    }
                    resolve();
                };
                img.src = image.url;
            });
        });

        return Promise.all([loadLibs()].concat(images)).then(function () {
            var doc = new window.jsPDF!('p', 'pt', 'a4');
            teOptions.doc = doc;

            // the heading row: its last line gives the columns
            heads.forEach(function (line, r) {
                line.forEach(function (obj, key) { obj.key = key; obj.rowIndex = r; });
            });
            var lastrow = heads.length - 1;
            while (lastrow >= 0) {
                heads[lastrow].forEach(function (obj) {
                    if (lastrow > 0 && obj.rect === null) { obj = heads[lastrow - 1][obj.key!]; }
                    if (obj !== null && obj.rowIndex! >= 0 && obj.style.hidden !== true) { teOptions.columns.push(obj); }
                });
                lastrow = teOptions.columns.length > 0 ? -1 : lastrow - 1;
            }
            cells.forEach(function (line) {
                var rowData: (string | number)[] = [];
                var rowCount = teOptions.rows.length;
                line.forEach(function (c, colKey) {
                    if (teOptions.columns[colKey] === undefined) {
                        teOptions.columns.push({ title: '', key: colKey, style: { hidden: true } });
                    }
                    rowData.push(c.text);
                    if (c.obj) {
                        teOptions.teCells[rowCount + ':' + colKey] = c.obj;
                    } else {
                        var copy: PdfCell = JSON.parse(JSON.stringify(teOptions.teCells[rowCount + ':' + (colKey - 1)] || {}));
                        copy.colspan = -1;
                        teOptions.teCells[rowCount + ':' + colKey] = copy;
                    }
                });
                if (rowData.length) { teOptions.rows.push(rowData); }
            });

            // cellopt: a heading's or a body cell's options (their spans are there whenever they are read)
            var prepareText = function (cell: AtCell, data: AtDrawData, cellopt: PdfCell | undefined) {
                var cs = cellopt !== undefined ? cellopt.colspan! : 0;
                if (cs < 0) { return false; }
                var cellWidth = cell.width;
                var textPosX = cell.textPos.x;
                var i = data.table.columns.indexOf(data.column);
                for (var c = 1; c < cs; c++) { cellWidth += data.table.columns[i + c].width; }
                if (cs > 1) {
                    if (cell.styles.halign === 'right') { textPosX = cell.textPos.x + cellWidth - cell.width; } else if (cell.styles.halign === 'center') { textPosX = cell.textPos.x + (cellWidth - cell.width) / 2; }
                }
                cell.width = cellWidth;
                cell.textPos.x = textPosX;
                if (cellopt !== undefined && cellopt.rowspan! > 1) { cell.height = cell.height * cellopt.rowspan!; }
                if (cell.styles.valign === 'middle' || cell.styles.valign === 'bottom') {
                    var lines = typeof cell.text === 'string' ? cell.text.split(/\r\n|\r|\n/g) : cell.text;
                    var lineCount = lines.length || 1;
                    if (lineCount > 2) { cell.textPos.y -= ((2 - FONT_ROW_RATIO) / 2 * data.row.styles.fontSize) * (lineCount - 2) / 3; }
                }
                return true;
            };

            var drawImage = function (cell: AtCell, item: PdfElement & { img: PdfImg }) {
                var image = teOptions.images[strHashCode(item.img.src)];
                if (image === undefined) { return; }
                var arCell = cell.width / cell.height;
                var arImg = item.img.width / item.img.height;
                var imgWidth = cell.width;
                var imgHeight = cell.height;
                var uy = 0;
                if (arImg <= arCell) {
                    imgHeight = Math.min(cell.height, item.img.height);
                    imgWidth = item.img.width * imgHeight / item.img.height;
                } else if (arImg > arCell) {
                    imgWidth = Math.min(cell.width, item.img.width);
                    imgHeight = item.img.height * imgWidth / item.img.width;
                }
                imgWidth *= PX2PT;
                imgHeight *= PX2PT;
                if (imgHeight < cell.height) { uy = (cell.height - imgHeight) / 2; }
                try { doc.addImage(image.src, cell.textPos.x, cell.y + uy, imgWidth, imgHeight); } catch (e) {}
                cell.textPos.x += imgWidth;
            };

            var drawElements = function (cell: AtCell, elements: PdfElement[]) {
                elements.forEach(function (item) {
                    if (item.div) {
                        var d = item.div;
                        doc.setDrawColor.apply(undefined, d.lcolor);
                        doc.setFillColor.apply(undefined, d.bcolor);
                        doc.setLineWidth(d.lwidth);
                        doc.rect(cell.x + d.left * teOptions.wScaleFactor, cell.y + d.top * teOptions.hScaleFactor, d.width * teOptions.wScaleFactor, d.height * teOptions.hScaleFactor, d.lwidth ? 'FD' : 'F');
                    } else if (item.img) {
                        drawImage(cell, item as PdfElement & { img: PdfImg });
                    }
                    drawElements(cell, item.children);
                });
            };

            var drawText = function (cell: AtCell, tags: PdfTag[] | null | undefined) {
                var x = cell.textPos.x;
                var y = cell.textPos.y;
                var style = { halign: cell.styles.halign, valign: cell.styles.valign };
                if (!tags || !tags.length) {
                    doc.autoTableText(cell.text, cell.textPos.x, cell.textPos.y, style);
                    return;
                }
                var b = false;
                var i = false;
                tags.forEach(function (tag) {
                    var txt = tag.txt;
                    var leadingspace = (txt.length && txt[0] === ' ') ? ' ' : '';
                    var trailingspace = (txt.length > 1 && txt[txt.length - 1] === ' ') ? ' ' : '';
                    txt = leadingspace + trimLeft(txt);
                    txt = trimRight(txt) + trailingspace;
                    if (tag.br) {
                        x = cell.textPos.x;
                        y += doc.internal.getFontSize();
                    }
                    if (tag.b) { b = true; } else if (tag.i) { i = true; }
                    if (b || i) { doc.setFontType((b && i) ? 'bolditalic' : b ? 'bold' : 'italic'); }
                    var w = doc.getStringUnitWidth(txt) * doc.internal.getFontSize();
                    if (w) {
                        // overflow 'ellipsize' is not 'linebreak': the text is only cut to the cell
                        while (txt.length && (x + w) > (cell.textPos.x + cell.width)) {
                            txt = txt.substring(0, txt.length - 1);
                            w = doc.getStringUnitWidth(txt) * doc.internal.getFontSize();
                        }
                        doc.autoTableText(txt, x, y, style);
                        x += w;
                    }
                    if (b || i) {
                        if (tag.b) { b = false; } else if (tag.i) { i = false; }
                        doc.setFontType((!b && !i) ? 'normal' : b ? 'bold' : 'italic');
                    }
                });
                cell.textPos.x = x;
                cell.textPos.y = y;
            };

            var atOptions: AtOptions = {
                styles: { cellPadding: 2, rowHeight: 12, fontSize: 8, fillColor: 255, textColor: 50, fontStyle: 'normal', overflow: 'ellipsize', halign: 'inherit', valign: 'middle' },
                headerStyles: { fillColor: [52, 73, 94], textColor: 255, fontStyle: 'bold', halign: 'inherit', valign: 'middle' },
                alternateRowStyles: { fillColor: 245 },
                margin: { left: 20, right: 10, top: 10, bottom: 10 },
                // jsPDF AutoTable's row height, as the plugin corrects it
                beforePageContent: function (data) {
                    if (data.pageCount === 1) {
                        data.table.rows.concat(data.table.headerRow).forEach(function (row) {
                            if (row.height > 0) {
                                row.height += (2 - FONT_ROW_RATIO) / 2 * row.styles.fontSize;
                                data.table.height += (2 - FONT_ROW_RATIO) / 2 * row.styles.fontSize;
                            }
                        });
                    }
                },
                createdHeaderCell: function (cell, data) {
                    cell.styles = Object.assign({}, data.row.styles);
                    var col = teOptions.columns[data.column.dataKey];
                    if (col === undefined) { return; }
                    if (col.rect !== undefined) {
                        var raw = data.row.raw[data.column.dataKey];
                        var rh;
                        cell.contentWidth = col.rect.width;
                        if (teOptions.heightRatio === undefined || teOptions.heightRatio === 0) {
                            rh = raw.rowspan ? raw.rect!.height / raw.rowspan : raw.rect!.height;
                            teOptions.heightRatio = cell.styles.rowHeight / rh;
                        }
                        rh = raw.rect!.height * teOptions.heightRatio;
                        if (rh > cell.styles.rowHeight) { cell.styles.rowHeight = rh; }
                    }
                    cell.styles.halign = 'center';
                    cell.styles.valign = 'middle';
                    if (col.style !== undefined && col.style.hidden !== true) { cell.styles.halign = col.style.align; }
                },
                createdCell: function (cell, data) {
                    var tecell = teOptions.teCells[data.row.index + ':' + data.column.dataKey];
                    cell.styles.halign = 'center';
                    cell.styles.valign = 'middle';
                    if (tecell !== undefined && tecell.style !== undefined && tecell.style.hidden !== true) { cell.styles.halign = tecell.style.align; }
                },
                drawHeaderCell: function (cell, data) {
                    var colopt = teOptions.columns[data.column.dataKey];
                    return colopt.style.hidden !== true && colopt.rowIndex! >= 0 ? prepareText(cell, data, colopt) : false;
                },
                drawCell: function (cell, data) {
                    var tecell = teOptions.teCells[data.row.index + ':' + data.column.dataKey];
                    if (prepareText(cell, data, tecell)) {
                        doc.rect(cell.x, cell.y, cell.width, cell.height, cell.styles.fillStyle);
                        if (tecell !== undefined && tecell.elements && tecell.elements.length) {
                            var hScale = cell.height / tecell.rect!.height;
                            if (hScale > teOptions.hScaleFactor) { teOptions.hScaleFactor = hScale; }
                            teOptions.wScaleFactor = cell.width / tecell.rect!.width;
                            var ySave = cell.textPos.y;
                            drawElements(cell, tecell.elements);
                            cell.textPos.y = ySave;
                            drawText(cell, tecell.tags);
                        } else {
                            drawText(cell, null);
                        }
                    }
                    return false;
                }
            };
            doc.autoTable(teOptions.columns, teOptions.rows, atOptions);
            return doc.output('blob');
        });
    };

    // ---------------------------------------------------------------- the file
    var WRITERS: Record<Exclude<RposExportType, 'pdf'>, Writer> = { csv: writeCsv, txt: writeCsv, sql: writeSql, json: writeJson, xml: writeXml, excel: writeExcel };

    /** The file of one type for the list root (a [data-rpos-table]): a promise of {name, type, data (text or Blob)} */
    var file = function (root: Element, type: RposExportType): Promise<RposExportFile> {
        var m = model(root);
        var spec = FILES[type];
        var name = m.name + '.' + spec[0];
        if (type === 'pdf') {
            return writePdf(m).then(function (blob) { return { name: name, type: spec[1], data: blob }; });
        }
        return Promise.resolve({ name: name, type: spec[1], data: WRITERS[type](m, type) });
    };

    // FileSaver's saveAs in Chrome: an object URL on a link with download, clicked
    var save = function (result: RposExportFile) {
        var blob = result.data instanceof Blob ? result.data : new Blob([result.data], { type: result.type });
        var link = document.createElement('a');
        link.download = result.name;
        link.rel = 'noopener';
        link.href = URL.createObjectURL(blob);
        setTimeout(function () { URL.revokeObjectURL(link.href); }, 40000);
        setTimeout(function () { link.dispatchEvent(new MouseEvent('click')); }, 0);
    };

    document.addEventListener('click', function (event) {
        var link = event.target && (event.target as Element).closest ? (event.target as Element).closest('[data-rpos-export-type]') : null;
        if (!link) { return; }
        event.preventDefault();
        var root = link.closest('[data-rpos-table]');
        var type = link.getAttribute('data-rpos-export-type') as RposExportType; // checked against FILES below
        if (!root || !root.querySelector('[data-rpos-grid]') || !FILES[type]) { return; }
        file(root, type).then(save, function (error: unknown) {
            if (window.console) { console.error(error); }
        });
    });

    window.rposExport = { file: file };
})();
