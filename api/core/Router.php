<?php
/**
 * Matches method and path to a route and runs its middleware and action.
 */
class Router {
    private $routes = [];
    
    public function addRoute($method, $path, $controller, $action, $middleware = []) {
        $this->routes[] = [
            'method' => $method,
            'path' => $path,
            'controller' => $controller,
            'action' => $action,
            'middleware' => $middleware
        ];
    }
    
    public function get($path, $controller, $action, $middleware = []) {
        $this->addRoute('GET', $path, $controller, $action, $middleware);
    }
    
    public function post($path, $controller, $action, $middleware = []) {
        $this->addRoute('POST', $path, $controller, $action, $middleware);
    }
    
    public function put($path, $controller, $action, $middleware = []) {
        $this->addRoute('PUT', $path, $controller, $action, $middleware);
    }
    
    public function delete($path, $controller, $action, $middleware = []) {
        $this->addRoute('DELETE', $path, $controller, $action, $middleware);
    }
    
    public function dispatch($method, $path): ApiResponse {
        foreach ($this->routes as $route) {
            if ($this->matchRoute($route, $method, $path)) {
                return $this->executeRoute($route, $path);
            }
        }
        
        return ApiResponse::error(t('common.endpoint_not_found'), 404);
    }
    
    private function matchRoute($route, $method, $path) {
        if ($route['method'] !== $method) return false;
        
        $routePath = trim($route['path'], '/');
        $requestPath = trim($path, '/');
        
        if ($routePath === $requestPath) {
            return true;
        }
        
        // Match patterns with {param}
        $pattern = preg_replace('/\{[^\}]+\}/', '([^/]+)', $routePath);
        $pattern = '#^' . $pattern . '$#';
        
        return preg_match($pattern, $requestPath);
    }
    
    private function executeRoute($route, $path): ApiResponse {
        $params = $this->extractParams($route['path'], $path);

        try {
            foreach ($route['middleware'] as $middlewareClass) {
                $middlewareInstance = new $middlewareClass();
                $middlewareInstance->handle();
            }

            $db = Registry::get('db');
            $auth = Registry::get('auth');
            $controller = new $route['controller']($db, $auth);
            $action = $route['action'];
            return $controller->$action($params);
        } catch (ApiError $e) {
            return $e->response;
        }
    }
    
    private function extractParams($routePath, $actualPath) {
        $routeParts = explode('/', trim($routePath, '/'));
        $pathParts = explode('/', trim($actualPath, '/'));
        $params = [];
        
        foreach ($routeParts as $i => $part) {
            if (preg_match('/\{([^\}]+)\}/', $part, $matches)) {
                $params[$matches[1]] = $pathParts[$i] ?? null;
            }
        }
        
        return $params;
    }
}

