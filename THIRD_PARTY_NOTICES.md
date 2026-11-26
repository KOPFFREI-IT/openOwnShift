# Third-Party Notices

OwnShift is licensed under the GNU Affero General Public License, version 3 only
(AGPL-3.0-only, see `LICENSE`).
That license applies only to OwnShift's own code. The following third-party
components are shipped with OwnShift and remain under their own licenses. Their
full license texts are included in the files listed below.

| Component | Version | License | Files in OwnShift | License text | Source |
|---|---|---|---|---|---|
| PHPMailer | 7.2.0 | LGPL-2.1 | `lib/PHPMailer/` | `lib/PHPMailer/LICENSE` | https://github.com/PHPMailer/PHPMailer |
| flatpickr (incl. German locale and stylesheet) | 4.6.13 | MIT | `public/js/lib/flatpickr.min.js`, `public/js/lib/flatpickr-de.js`, `public/css/lib/flatpickr.min.css` | `public/js/lib/LICENSE-flatpickr.txt` | https://github.com/flatpickr/flatpickr |
| QRCode.js (contains "QRCode for JavaScript" by Kazuhiko Arase, MIT) | no release version (minified build of the repository) | MIT | `public/js/lib/qrcode.min.js` | `public/js/lib/LICENSE-qrcodejs.txt` | https://github.com/davidshimjs/qrcodejs |
| Feather icons (individual icons embedded as inline SVG) | not versioned per icon | MIT | inline SVG in the user interface | `public/js/lib/LICENSE-feather.txt` | https://github.com/feathericons/feather |

## Notes

- All bundled components are compatible with the AGPL-3.0: the LGPL-2.1
  (PHPMailer) and the MIT license (flatpickr, QRCode.js, Feather) allow
  combining them with AGPL-licensed code.
- PHPMailer is shipped unmodified as PHP source code. Under the LGPL-2.1 you
  may replace or modify the files in `lib/PHPMailer/`; the AGPL-3.0 of
  OwnShift does not restrict your rights to PHPMailer itself.
- `lib/TOTP/TOTP.php` is part of OwnShift's own code (RFC 6238/4226
  implementation) and is covered by `LICENSE`.
- "QR Code" is a registered trademark of DENSO WAVE INCORPORATED.
- Development tools (PHPUnit, PHPStan, ESLint, Playwright, knip and their
  dependencies) are used only for testing and are not part of the
  distribution package.
