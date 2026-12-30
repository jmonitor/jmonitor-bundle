# Inside another page

The screens can be shown inside a page of your own, with its routes, its layout and its access control. For EasyAdmin, this is already done: see [Inside EasyAdmin](../README.md#inside-easyadmin).

Your application provides:

- three routes with a free path parameter: the page, the fragment that refreshes it, and the actions, posted;
- an implementation of `HostUrlsInterface` that generates their URLs, with `$query` in the query string;
- a layout with the HTML inside an element of class `jm`, and the stylesheets and scripts of the page.

To know:

- **Access is entirely yours**: `dashboard.enabled` and `dashboard.permission` only apply to the `/jmonitor` page. The `_jmonitor` route default and `doNotRecord()` keep these pages out of what is recorded, even when access is refused.
- **The actions** need the page and action routes to be both stateless or neither, and your `trusted_proxies` to be set behind a reverse proxy.
- **The theme** is dark by default: `data-jm-theme="light"` on the `jm` element gives the light one, `"auto"` follows `data-bs-theme`.
- **With Turbo Drive**, put `data-turbo="false"` on the `jm` element.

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
