# Inside another page

The screens can be shown inside a page of your own, such as a back office, with its routes, its layout and its access control. For EasyAdmin, this is already done: see [Inside EasyAdmin](easyadmin.md).

## What the bundle gives

The `Jmonitor\JmonitorBundle\Embed\JmonitorPage` service has four calls. The first three take the request, the path of a screen (`''` for the Overview, `queries`, `background`, `stack/mysql`…) and your URLs:

| Call | Returns |
|---|---|
| `page()` | a `PageContent`: the `html` to show, its `title`, the `stylesheets` and `scripts` to load, and the `headers` to put on your response |
| `fragment()` | the `Response` the page fetches to refresh itself |
| `action()` | a `303` redirect to the screen, once the action posted from the page has run |
| `doNotRecord()` | nothing: it marks the request as not recorded; the three calls above do it too |

- An unknown path answers 404. Without the TwigBundle, `page()` and `fragment()` answer 404.
- `action()` answers 405 when the request is not a `POST`, 404 when the screen has no such action, and 403 when the request fails the check described under [Actions](#actions).
- With `hostHeader: true`, the period, the actions and `Live` leave the `html` for `PageContent::$actions`, to show in a header of your own, the version of the bundle, which opens the JMonitor screen, for `PageContent::$version`, the counters of the raised checks for `PageContent::$alerts`, and the name of the screen is only read by a screen reader. Give `fragment()` the same option.

## What your application provides

- Three routes with a free path parameter: one for the page, one for the fragment, and one for the actions, which accepts `POST`.
- An implementation of `Jmonitor\JmonitorBundle\Embed\HostUrlsInterface` that generates their URLs, with every entry of `$query` as a query-string parameter of the same name: the screens read them from the query string of your request.
- Its own layout: the `html` inside an element of class `jm`, the stylesheets and scripts of the `PageContent` in its `<head>`, the scripts with `defer`, and the headers of the `PageContent` on its response.

## Access

Access control is entirely yours: `dashboard.enabled` and `dashboard.permission` only apply to the `/jmonitor` page.

- Call `doNotRecord()` before your own access check, so that a refused request is not recorded.
- Give your routes the default `_jmonitor: true` (the constant `JmonitorPage::NOT_RECORDED`), so that a request your firewall refuses before it reaches the controller is not recorded either.

## Actions

When your application has CSRF protection and a session, and the action route is not stateless, an action needs the CSRF token the page puts in its form. Otherwise it must come from the same origin (`Sec-Fetch-Site`, else `Origin`): behind a reverse proxy, your application must therefore know its public scheme and host (`trusted_proxies`).

Declare the page and action routes the same way: both stateless, or neither.

## Theme

The screens are dark by default. `data-jm-theme="light"` on the `jm` element gives the light theme. With `data-jm-theme="auto"`, they follow a Bootstrap colour mode set on an ancestor: light under `data-bs-theme="light"`, dark otherwise.

If your application uses Turbo Drive, put `data-turbo="false"` on the `jm` element, so that every link of the screens loads a full page.

## A complete example

```php
// src/Controller/Admin/MonitoringController.php
namespace App\Controller\Admin;

use Jmonitor\JmonitorBundle\Embed\JmonitorPage;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

final class MonitoringController extends AbstractController
{
    public function __construct(
        private readonly JmonitorPage $jmonitor,
        private readonly MonitoringUrls $urls,
    ) {}

    public function page(Request $request, string $path): Response
    {
        $this->jmonitor->doNotRecord($request);
        $this->denyAccessUnlessGranted('ROLE_ADMIN');

        $content = $this->jmonitor->page($request, $path, $this->urls);

        return $this->render('admin/monitoring.html.twig', ['content' => $content], new Response(headers: $content->headers));
    }

    public function fragment(Request $request, string $path): Response
    {
        $this->jmonitor->doNotRecord($request);
        $this->denyAccessUnlessGranted('ROLE_ADMIN');

        return $this->jmonitor->fragment($request, $path, $this->urls);
    }

    public function action(Request $request, string $path): Response
    {
        $this->jmonitor->doNotRecord($request);
        $this->denyAccessUnlessGranted('ROLE_ADMIN');

        return $this->jmonitor->action($request, $path, $this->urls);
    }
}
```

```php
// src/Controller/Admin/MonitoringUrls.php
namespace App\Controller\Admin;

use Jmonitor\JmonitorBundle\Embed\HostUrlsInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

final class MonitoringUrls implements HostUrlsInterface
{
    public function __construct(private readonly UrlGeneratorInterface $router) {}

    public function page(string $path, array $query = []): string
    {
        return $this->router->generate('admin_monitoring', ['path' => $path] + $query);
    }

    public function fragment(string $path, array $query = []): string
    {
        return $this->router->generate('admin_monitoring_fragment', ['path' => $path] + $query);
    }

    public function action(string $path): string
    {
        return $this->router->generate('admin_monitoring_action', ['path' => $path]);
    }
}
```

```yaml
# config/routes/monitoring.yaml
admin_monitoring:
    path: /admin/monitoring/{path}
    controller: App\Controller\Admin\MonitoringController::page
    requirements: { path: '.*' }
    defaults: { path: '', _jmonitor: true }
    methods: [GET]

admin_monitoring_fragment:
    path: /admin/monitoring-fragment/{path}
    controller: App\Controller\Admin\MonitoringController::fragment
    requirements: { path: '.*' }
    defaults: { path: '', _jmonitor: true }
    methods: [GET]

admin_monitoring_action:
    path: /admin/monitoring-action/{path}
    controller: App\Controller\Admin\MonitoringController::action
    requirements: { path: '.*' }
    defaults: { path: '', _jmonitor: true }
    methods: [POST]
```

```twig
{# templates/admin/monitoring.html.twig #}
{% extends 'admin/base.html.twig' %}

{% block title %}{{ content.title }}{% endblock %}

{% block stylesheets %}
    {{ parent() }}
    {% for stylesheet in content.stylesheets %}
        <link rel="stylesheet" href="{{ stylesheet }}">
    {% endfor %}
{% endblock %}

{% block javascripts %}
    {{ parent() }}
    {% for script in content.scripts %}
        <script src="{{ script }}" defer></script>
    {% endfor %}
{% endblock %}

{% block body %}
    <div class="jm" data-jm-theme="light">{{ content.html|raw }}</div>
{% endblock %}
```
