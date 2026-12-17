<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class CheckPermission
{
    /**
     * Handle an incoming request.
     *
     * @param  \Closure(\Illuminate\Http\Request): (\Symfony\Component\HttpFoundation\Response)  $next
     */
    public function handle(Request $request, Closure $next, ?string $module = null, ?string $action = null): Response
    {
        $user = $request->user();
        
        if (!$user) {
            return redirect()->route('login');
        }
        
        // Routes with their own rule
        $routeRule = config('permissions.route_permissions', [])[$request->route()?->getName() ?? ''] ?? null;
        if (!$module && $routeRule !== null) {
            return $this->satisfiesRule($user, $routeRule)
                ? $next($request)
                : $this->deny($request, 'this action');
        }

        // Auto-detect module and action from route if not provided
        if (!$module || !$action) {
            [$detectedModule, $detectedAction] = $this->detectFromRoute($request);
            $module = $module ?? $detectedModule;
            $action = $action ?? $detectedAction;
        }
        
        // Refuse what cannot be matched to a permission. Allowing it once left
        // log deletion, IP bans and bulk delete open to every signed-in user.
        if (!$module || !$action) {
            \Log::warning('Route has no permission rule', ['route' => $request->route()?->getName()]);

            return $this->deny($request, 'this page');
        }
        
        // Client users (role "Client") have implicit access to helpdesk tickets and reports
        // Data isolation is handled at the controller level via project access
        if ($this->isClientUserWithImplicitAccess($user, $module, $action)) {
            return $next($request);
        }
        
        $permission = "{$module}.{$action}";
        
        // Check if user has the specific permission
        $hasPermission = $user->hasPermission($permission);
        
        // If not, check if this is a parent module with sub-modules
        // User should have access if they have permission to ANY sub-module
        if (!$hasPermission) {
            $hasPermission = $this->checkSubModuleAccess($user, $module, $action);
        }
        
        if (!$hasPermission) {
            // Get module label for error message
            $moduleLabels = config('permissions.modules', []);
            $moduleLabel = $moduleLabels[$module] ?? ucfirst(str_replace('_', ' ', $module));
            
            return $this->deny($request, $moduleLabel);
        }
        
        return $next($request);
    }

    protected function deny(Request $request, string $what): Response
    {
        if ($request->expectsJson()) {
            return response()->json([
                'error' => 'Unauthorized',
                'message' => 'You do not have permission to perform this action.',
            ], 403);
        }

        // Everyone lands on the dashboard after login. Sending them "back" from it
        // returns to the login page, which forwards here again, forever.
        if ($request->routeIs('dashboard', 'dashboard.index')) {
            return $request->user()->isClientUser()
                ? redirect()->route('helpdesk.index')
                : redirect()->route('profile.index');
        }

        return redirect()->back()->with('error', "You do not have permission to access {$what}.");
    }

    /** True when the user meets any one of the listed requirements. */
    protected function satisfiesRule($user, array $rule): bool
    {
        foreach ($rule as $requirement) {
            $met = match ($requirement) {
                '@any' => true,
                '@administrator' => $user->role?->is_active && $user->role->name === 'Administrator',
                default => $user->hasPermission($requirement),
            };

            if ($met) {
                return true;
            }
        }

        return false;
    }
    
    /**
     * Check if user is a client user with implicit access to certain modules
     * Client users have automatic access to helpdesk tickets and reports
     * Data isolation is handled at the controller level
     */
    protected function isClientUserWithImplicitAccess($user, string $module, string $action): bool
    {
        // Only applies to users with "Client" role
        if (!$user->role || $user->role->name !== 'Client') {
            return false;
        }
        
        // Client users have implicit view access to helpdesk and its sub-modules
        // They can view tickets, reports, and create tickets for their projects
        $clientAllowedModules = [
            'helpdesk' => ['view'],
            'helpdesk_tickets' => ['view', 'create'],
            'helpdesk_reports' => ['view'],
        ];
        
        if (isset($clientAllowedModules[$module])) {
            return in_array($action, $clientAllowedModules[$module]);
        }
        
        return false;
    }
    
    /**
     * Detect module and action from route name
     */
    protected function detectFromRoute(Request $request): array
    {
        $route = $request->route();
        
        if (!$route) {
            return [null, null];
        }
        
        $routeName = $route->getName();
        
        if (!$routeName) {
            return [null, null];
        }
        
        $routeMapping = config('permissions.route_mapping', []);
        $actionMapping = config('permissions.action_mapping', []);
        $tabMapping = config('permissions.tab_mapping', []);
        
        // Sort by length descending to match more specific routes first
        uksort($routeMapping, function($a, $b) {
            return strlen($b) - strlen($a);
        });
        
        foreach ($routeMapping as $prefix => $module) {
            if (str_starts_with($routeName, $prefix . '.') || $routeName === $prefix) {
                // Check if this module has tab-based sub-modules
                if (isset($tabMapping[$prefix])) {
                    // Only the index page is chosen by ?tab=. For everything else the
                    // route itself says what is being changed; trusting the query
                    // string let one sub-module's permission act on another.
                    $isIndex = $routeName === $prefix || $routeName === $prefix . '.index';
                    $tab = $isIndex
                        ? $request->query('tab')
                        : $this->tabFromRoute($prefix, $routeName, $route->parameter('type'), $tabMapping[$prefix]);
                    
                    // If no tab specified, return parent module to allow checkSubModuleAccess to work
                    if (!$tab) {
                        $module = $prefix; // Use prefix as module identifier for sub-module check
                    } else {
                        $module = $tabMapping[$prefix][$tab] ?? $module;
                    }
                }
                
                // Extract action from route name
                $routeAction = $routeName === $prefix ? 'index' : str_replace($prefix . '.', '', $routeName);
                
                // Handle nested actions like 'assets.store' -> 'store'
                $actionParts = explode('.', $routeAction);
                $routeAction = end($actionParts);
                
                $action = $actionMapping[$routeAction] ?? null;
                
                return [$module, $action];
            }
        }
        
        return [null, null];
    }
    
    /**
     * Which sub-module a non-index route belongs to, e.g.
     * settings.integrations.email.update -> email.
     */
    protected function tabFromRoute(string $prefix, string $routeName, $type, array $tabs): ?string
    {
        $segment = explode('.', substr($routeName, strlen($prefix) + 1))[0];

        // .../{type}/{id}/toggle-status carries the sub-module in the URL
        $candidates = $segment === 'toggle-status' ? [$type] : [$segment, $segment . 's'];

        foreach ($candidates as $candidate) {
            if (is_string($candidate) && isset($tabs[$candidate])) {
                return $candidate;
            }
        }

        // helpdesk.store, helpdesk.show, helpdesk.reply ... are about tickets
        return $prefix === 'helpdesk' ? 'tickets' : null;
    }

    /**
     * Check if user has access to any sub-module of a parent module
     * This handles cases like 'helpdesk' checking 'helpdesk_tickets', 'helpdesk_templates', etc.
     * Also handles tab-based modules like 'settings.integrations' checking all integration tabs
     */
    protected function checkSubModuleAccess($user, string $module, string $action): bool
    {
        $permissions = $user->role?->is_active ? ($user->role->permissions ?? []) : [];
        
        if (!is_array($permissions)) {
            return false;
        }
        
        // Check for tab-based sub-modules first (e.g., settings.integrations)
        $tabMapping = config('permissions.tab_mapping', []);
        if (isset($tabMapping[$module])) {
            foreach ($tabMapping[$module] as $tab => $subModule) {
                $permission = "{$subModule}.{$action}";
                if (in_array($permission, $permissions)) {
                    return true;
                }
            }
        }
        
        // Check for any sub-module permission (e.g., helpdesk_tickets.view, helpdesk_templates.view)
        // Convert module format: settings.integrations -> settings_integrations
        $modulePrefix = str_replace('.', '_', $module);
        foreach ($permissions as $permission) {
            if (str_starts_with($permission, $modulePrefix . '_') && str_ends_with($permission, '.' . $action)) {
                return true;
            }
        }
        
        return false;
    }
}
