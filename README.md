# AFRIK Phase F empty-role-array validation fix

## Root cause

`syncUserRoles()` used Laravel's `required|array` validation for `roles`. Laravel treats an empty array as empty for the `required` rule, so the intended request `{"roles": []}` was rejected with HTTP 422. An empty array is a valid instruction to revoke all roles.

## Change

In `app/Http/Controllers/Api/Admin/AdminRoleController.php`, change the `roles` validation rule to `present|array|max:20`.

This still requires the field to be included and to be an array, but permits an empty array. Validation of each supplied role, role existence, super-admin assignment protection, last-super-admin protection, audit logging, and authorization are unchanged.

No migration is required.

## Apply

From the AFRIK project root:

```bash
unzip -o AFRIK-phase-F-empty-role-array-fix.zip -d .
php -l app/Http/Controllers/Api/Admin/AdminRoleController.php
php artisan optimize:clear
php artisan test --filter=AdminRolesAndPermissionsApiTest
php artisan test
```

Ensure PHPUnit is configured to use `afrik_wallet_test`, not the production database.
