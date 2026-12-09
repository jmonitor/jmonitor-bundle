# Inside EasyAdmin

![The Overview inside EasyAdmin](images/easyadmin.png)

If your application has EasyAdmin 5.10.4 or later, the screens can be shown inside its back office, with its colours, its font and its light or dark scheme. Nothing else to install, and the `/jmonitor` route import is not needed for these pages.

Coming from `jmonitor/easyadmin-bundle`? See the [upgrade guide](../UPGRADE-3.0.md#from-jmonitoreasyadmin-bundle-1x).

## Turning it on

```yaml
# config/packages/jmonitor.yaml
jmonitor:
    easyadmin: true
```

Then add a link to the menu of your dashboard:

```php
// src/Controller/Admin/DashboardController.php
public function configureMenuItems(): iterable
{
    // ...
    yield MenuItem::linkToRoute('JMonitor', 'internal:desktop', 'admin_jmonitor_index');
}
```

- The route is named after the route of the dashboard, followed by `_jmonitor_index`: `admin_jmonitor_index` for a dashboard whose route is `admin`.
- The link stays selected on every JMonitor screen. A link to one screen, with `['path' => 'stack']` as route parameters, is selected on that screen and the ones under it.
- When you turn the option off, remove the link too: EasyAdmin fails on a link to a route that no longer exists.
- Turned on without EasyAdmin, or with an older version, the option stops the container build with a message that says why. It cannot be read from an environment variable, since its routes are fixed when the container is built; `permission` can.

## Addresses

The pages live under the path of each dashboard: `/admin/jmonitor`, `/admin/jmonitor/queries`… for a dashboard at `/admin`. They exist under every dashboard of your application.

A dashboard at `/` puts these pages at `/jmonitor`, the address of the standalone page: the first of the two declared wins, so give the `/jmonitor` route import another prefix, or leave it out.

## Access

**Without `permission`, every user of the back office sees the SQL queries of your application and the identifiers of its users.**

- The pages sit under the path of the dashboard, so the `access_control` rule that protects your back office, such as one on `^/admin`, covers them.
- A protection that does not depend on the path, such as an `#[IsGranted]` attribute on the dashboard controller, does not cover them: set `permission`, or add an `access_control` rule on `^/admin/jmonitor`.
- The pages exist under every dashboard, including one opened to less trusted users.

`permission` is checked on top of it, on every page, refresh and action. It needs the SecurityBundle. Give the menu link the same permission to hide it from the others:

```yaml
# config/packages/jmonitor.yaml
jmonitor:
    easyadmin:
        permission: ROLE_ADMIN
```

```php
yield MenuItem::linkToRoute('JMonitor', 'internal:desktop', 'admin_jmonitor_index')
    ->setPermission('ROLE_ADMIN');
```

A `permission` read from an environment variable that turns out empty refuses the pages to everyone. `dashboard.enabled` and `dashboard.permission` only apply to the `/jmonitor` page.

## Good to know

- These pages are not recorded, even when access is refused.
- When your application has a `csp_nonce` Twig function, the stylesheets and the script of the screens carry its nonce.
- With the option off, the bundle adds nothing to EasyAdmin.
