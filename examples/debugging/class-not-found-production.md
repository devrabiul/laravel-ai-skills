# `Class "App\Services\PdfService" not found` only in production

**Prompt**

> Works on my Mac, fails on the Ubuntu server: Target class [App\Services\PdfService] does not exist.

## Investigation

- `php scripts/log-summary.php .` groups 312 occurrences of `BindingResolutionException` with first
  app frame `app/Http/Controllers/InvoiceController.php:18`.
- `ls app/Services/` on the server shows `PDFService.php`.
- `git log --follow app/Services/PDFService.php` shows the file was renamed only by case on macOS,
  which Git on a case-insensitive filesystem did not record.

**Root cause (confirmed):** PSR-4 maps `App\Services\PdfService` to `app/Services/PdfService.php`.
Linux filesystems are case-sensitive, so the file `PDFService.php` is not found. macOS (case-insensitive)
hides the mismatch.

## Fix

```bash
git mv app/Services/PDFService.php app/Services/PdfServiceTmp.php
git mv app/Services/PdfServiceTmp.php app/Services/PdfService.php
```

Then deploy. Running `composer dump-autoload` was not required for PSR-4 lookups, but the deploy
already runs `composer install --optimize-autoloader`, which regenerates the classmap.

## Prevention

Run the test suite in CI on Linux. Optionally enable `git config core.ignorecase false` locally.
