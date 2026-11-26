# IDOR on invoice download

**Prompt**

> Audit the billing module (`app/Http/Controllers/Billing`, `routes/web.php`). Laravel 12.

## Scope

In scope: billing controllers, routes, `Invoice` model and policy. Out of scope: payment provider
integration and infrastructure. Static review only, plus feature tests run locally by the user.

## Candidate

`security-scan.php` reports:

```
[MEDIUM] S030 (A01, confidence low)  Possible IDOR: download() loads a record by ID without a visible authorization check
  at: app/Http/Controllers/Billing/InvoiceController.php:41
```

## Verification of the candidate

```php
// routes/web.php
Route::middleware('auth')->get('/invoices/{id}/pdf', [InvoiceController::class, 'download']);

// InvoiceController.php:41
public function download(int $id)
{
    $invoice = Invoice::findOrFail($id);
    return Storage::disk('local')->download($invoice->pdf_path);
}
```

- No `can:` middleware on the route, no `Gate::authorize`, and the query is not scoped to the user.
- `InvoicePolicy::view()` exists but is never called.
- Invoice IDs are sequential integers.

## Finding

### LSA-002: Any authenticated user can download any customer's invoice
- **Severity:** High
- **Status:** Confirmed
- **Location:** `app/Http/Controllers/Billing/InvoiceController.php:41` (`GET /invoices/{id}/pdf`)
- **Category:** Broken Access Control (OWASP A01:2021)
- **Description:** The download action loads an invoice by ID without checking that it belongs to
  the authenticated user.
- **Evidence:** `Invoice::findOrFail($id)` followed by `Storage::download()`; no policy or ownership
  check on the route or in the method.
- **Impact:** Any registered user can enumerate IDs and download other customers' invoices
  (names, addresses, purchase history).
- **Remediation:**
  ```php
  Route::middleware('auth')->get('/invoices/{invoice}/pdf', [InvoiceController::class, 'download'])
      ->can('view', 'invoice');

  public function download(Invoice $invoice)
  {
      return Storage::disk('local')->download($invoice->pdf_path, "invoice-{$invoice->number}.pdf");
  }
  ```
  Make sure `InvoicePolicy::view()` checks `$user->id === $invoice->user_id` (or team membership).
  Consider `Response::denyAsNotFound()` to avoid confirming that the invoice exists.
- **Verification:**
  ```php
  public function test_user_cannot_download_another_users_invoice(): void
  {
      $owner = User::factory()->create();
      $other = User::factory()->create();
      $invoice = Invoice::factory()->for($owner)->create();

      $this->actingAs($other)->get("/invoices/{$invoice->id}/pdf")->assertForbidden();
      $this->actingAs($owner)->get("/invoices/{$invoice->id}/pdf")->assertOk();
  }
  ```
