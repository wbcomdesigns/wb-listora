# qrcode-generator (bundled)

| Item | Value |
|------|-------|
| Library | qrcode-generator, PHP build (`php/qrcode.php`) |
| Author | Kazuhiko Arase |
| License | MIT |
| Source | https://github.com/kazuhikoarase/qrcode-generator |
| Copied from | Learnomy's bundled copy (fetched 2026-05-20), unchanged |

Third-party: do not reformat, keep the license header. Loaded only by
`WBListora\Core\Review_Share::qr_svg()`, behind `class_exists( 'QRCode' )`
so another plugin's copy of the same class is reused, never declared twice.
