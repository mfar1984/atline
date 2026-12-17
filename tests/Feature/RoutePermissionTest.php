<?php

namespace Tests\Feature;

use App\Http\Middleware\CheckPermission;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use ReflectionMethod;
use Tests\TestCase;

/**
 * Every route behind the permission middleware must resolve to a permission that
 * exists. An unmapped route is refused at run time, so this catches a forgotten
 * one before users do.
 */
class RoutePermissionTest extends TestCase
{
    public function test_every_protected_route_has_a_rule(): void
    {
        $detect = new ReflectionMethod(CheckPermission::class, 'detectFromRoute');
        $matrix = config('permissions.matrix');
        $tabbed = array_keys(config('permissions.tab_mapping'));
        $checked = 0;

        foreach (Route::getRoutes() as $route) {
            $middleware = $route->gatherMiddleware();
            if (! in_array('permission', $middleware, true)) {
                continue;
            }
            $checked++;
            $name = $route->getName();
            $this->assertNotNull($name, "{$route->uri()} needs a name");

            if ($rule = config('permissions.route_permissions')[$name] ?? null) {
                foreach ($rule as $requirement) {
                    if (! str_starts_with($requirement, '@')) {
                        [$module, $action] = explode('.', $requirement);
                        $this->assertArrayHasKey($action, $matrix[$module] ?? [], "{$name}: {$requirement}");
                    }
                }

                continue;
            }

            $request = Request::create('/' . ltrim(preg_replace('/\{\w+\??\}/', '1', $route->uri()), '/'));
            $route->bind($request);
            if (str_contains($route->uri(), '{type}')) {
                $route->setParameter('type', 'locations');
            }
            $request->setRouteResolver(fn () => $route);

            [$module, $action] = $detect->invoke(new CheckPermission, $request);
            $this->assertNotNull($action, "{$name} has no action");

            // Only a tabbed index may stay on the parent module
            if (in_array($module, $tabbed, true)) {
                $this->assertStringEndsWith('.index', $name, "{$name} does not say which sub-module it changes");
            } else {
                $this->assertArrayHasKey($module, $matrix, "{$name}: unknown module {$module}");
            }
        }

        $this->assertGreaterThan(90, $checked);
    }
}
