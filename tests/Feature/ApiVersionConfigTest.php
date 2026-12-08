<?php

namespace Tests\Feature;

use PHPUnit\Framework\TestCase;
use App\Core\Bootstrap;

/**
 * The API status endpoint reports the version defined once in
 * config/app.php instead of a hardcoded literal.
 */
class ApiVersionConfigTest extends TestCase
{
    public function test_config_defines_a_version()
    {
        $config = require dirname(__DIR__, 2) . '/config/app.php';
        $this->assertArrayHasKey('version', $config);
        $this->assertNotEmpty($config['version']);
    }

    public function test_status_route_reads_version_from_config()
    {
        // Source guard: the route must read the version from the config
        // array (a fallback literal for missing config is allowed).
        $routes = file_get_contents(dirname(__DIR__, 2) . '/routes/api.php');
        $this->assertStringContainsString("\$config['version']", $routes, 'the status route must read the version from config/app.php');
    }

    public function test_status_endpoint_reads_version_from_config()
    {
        putenv('PHPUNIT_TEST=1');

        $method = new \ReflectionMethod(Bootstrap::class, 'loadRoutes');
        $method->setAccessible(true);
        $method->invoke(null);

        $request = new \flight\net\Request();
        $request->url = '/api/v1/status';
        $request->method = 'GET';
        $request->query = new \flight\util\Collection([]);

        $engine = \Flight::app();
        $loaderProp = (new \ReflectionClass($engine))->getProperty('loader');
        $loader = $loaderProp->getValue($engine);
        $instancesProp = (new \ReflectionClass($loader))->getProperty('instances');
        $instances = $instancesProp->getValue($loader);
        $instances['request'] = $request;
        $instancesProp->setValue($loader, $instances);

        // A distinctive config value proves the endpoint reads config
        // (not the fallback literal).
        \Flight::set('config', ['version' => '9.9.9-config-test']);
        \Flight::response()->clearBody()->status(200);

        $route = \Flight::router()->route($request);
        $this->assertNotFalse($route, '/api/v1/status must be routed');
        $this->assertSame('/api/v1/status', $route->pattern);
        ($route->callback)();

        $this->assertStringContainsString('9.9.9-config-test', (string) \Flight::response()->getBody());

        \Flight::set('config', null);
    }
}
