import json
import sys
from openpyxl import Workbook
from openpyxl.styles import Alignment, Font, PatternFill
from openpyxl.utils import get_column_letter


def main():
    if len(sys.argv) != 2:
        raise ValueError("Usage: export_xlsx.py <output-file>")
    payload = json.load(sys.stdin)
    rows = payload.get("results", [])

    workbook = Workbook()
    sheet = workbook.active
    sheet.title = "Pages"

    headers = ["Page Title", "URL"]
    include_published = payload.get("include_published", False)
    if include_published:
        headers = ["Video Title", "URL", "Published (UTC)"]
    sheet.append(headers)

    for cell in sheet[1]:
        cell.font = Font(bold=True, color="FFFFFF")
        cell.fill = PatternFill("solid", fgColor="263752")
        cell.alignment = Alignment(vertical="center")

    for row in rows:
        title = row.get("title") or ""
        url = row.get("url") or ""
        values = [title, url]
        if include_published:
            values.append(row.get("published") or "")
        sheet.append(values)

        cur_row = sheet.max_row
        cell_title = sheet.cell(cur_row, 1)
        cell_title.data_type = "s"
        cell_title.alignment = Alignment(vertical="top", wrap_text=True)

        cell_url = sheet.cell(cur_row, 2)
        cell_url.data_type = "s"
        cell_url.alignment = Alignment(vertical="top")
        if url:
            cell_url.hyperlink = str(url)
            cell_url.style = "Hyperlink"
        if include_published:
            sheet.cell(cur_row, 3).data_type = "s"

    widths = {1: 60, 2: 80}
    if include_published:
        widths[3] = 30
    for col, width in widths.items():
        sheet.column_dimensions[get_column_letter(col)].width = width

    sheet.freeze_panes = "A2"
    sheet.auto_filter.ref = sheet.dimensions
    sheet.row_dimensions[1].height = 24

    workbook.save(sys.argv[1])


if __name__ == "__main__":
    try:
        main()
    except Exception as exc:
        print(str(exc), file=sys.stderr)
        sys.exit(1)
