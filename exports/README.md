# Exports

These templates render the print views of the planning. They are included only by `api/controllers/ExportController.php`, where sign-in and permissions have already been checked. The week's data comes in `$data` (`api/services/ExportData.php`): only the areas the user may export, before the release only for planning roles, notes by the same rule as in communication (`MessageVisibility`). Shared HTML building blocks are in `api/services/ExportHtml.php`. The directory is not reachable from the web (`.htaccess`).

| File | Content | Endpoint |
|---|---|---|
| `export_pdf.php` | schedule by day, areas as rows | `GET /export/areas/{year}/{week}` |
| `export_pdf_mitarbeiter.php` | week plan per employee | `GET /export/employees/{year}/{week}` |
| `export_pdf_timeline.php` | week overview as a timeline | `GET /export/timeline/{year}/{week}` |

The PDF exports deliver print-ready HTML; the PDF comes from the browser's print dialog. Each print view sends its own Content-Security-Policy: style blocks only with the page's nonce, no style attributes (dynamic values through `ExportHtml::styleClass()`), the print script from `public/js/seiten/drucken.js`. Links from the interface use short-lived export tokens (`POST /export-token`), so no session token ends up in a URL.

Calendar files (ICS) are not made here but in `api/services/CalendarService.php` (content) and `api/services/IcsCalendar.php` (format). They serve the calendar feed, the week export (`GET /export/ics/{employee_id}`, `GET /export/ics-bulk/{year}/{week}`) and sending by e-mail.

Adding an export of your own is described step by step in `docs/customizing.md`.
