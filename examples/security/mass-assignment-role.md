# Mass assignment privilege escalation

**Prompt**

> Review the profile update flow for security issues.

## Evidence

```php
// app/Models/User.php
protected $fillable = ['name', 'email', 'password', 'role'];

// app/Http/Controllers/ProfileController.php
public function update(ProfileUpdateRequest $request)
{
    $request->user()->update($request->all());
    return back();
}

// app/Providers/AppServiceProvider.php
Gate::before(fn (User $user) => $user->role === 'admin' ? true : null);
```

`ProfileUpdateRequest::rules()` validates only `name` and `email`, but `$request->all()` passes every
submitted field, including `role`, and `role` is fillable.

Scanner hits that led here: `S006` (raw request input into `update`), `S007` (`role` fillable) and
`S025` (`Gate::before`).

## Finding

### LSA-001: Users can grant themselves the admin role via the profile form
- **Severity:** Critical (any registered user becomes an administrator; registration is open)
- **Status:** Confirmed
- **Location:** `app/Http/Controllers/ProfileController.php:22`, `app/Models/User.php:14`
- **Category:** Broken Access Control / Mass Assignment (OWASP A01:2021)
- **Impact:** Submitting `role=admin` with the profile form makes the `Gate::before` check pass for
  every ability. That gives full administrative access.
- **Remediation:**
  ```php
  $request->user()->update($request->validated());   // only name, email
  ```
  Remove `role` from `$fillable`. Change roles only in an admin-only action that sets the attribute
  explicitly (`$user->forceFill(['role' => $role])->save()` after authorization).
- **Verification:** a feature test posts `['name' => 'x', 'email' => 'x@example.test', 'role' => 'admin']`
  and asserts the user's role is unchanged, and that an admin-only route still returns 403.
