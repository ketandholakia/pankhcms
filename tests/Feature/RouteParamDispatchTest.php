<?php

namespace Tests\Feature;

use PHPUnit\Framework\TestCase;
use App\Core\Bootstrap;
use App\Models\Page;

/**
 * Flight v3's Dispatcher (and Router) run with strict_types and hand URL
 * parameters to controllers as STRINGS. Route-param methods must
 * therefore not type-hint scalars Flight cannot provide: an `int $id`
 * signature turned every parametrised admin route (page edit/update/
 * delete, menu items, content types, tags) into a 500 TypeError on
 * first use. This test dispatches a real matched route through the very
 * same dispatcher call the engine makes.
 */
class RouteParamDispatchTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        putenv('PHPUNIT_TEST=1');
        $_SERVER['REQUEST_URI'] = $_SERVER['REQUEST_URI'] ?? '/';

        $helpers = new \ReflectionMethod(Bootstrap::class, 'loadHelpers');
        $helpers->invoke(null);

        $initBlade = new \ReflectionMethod(Bootstrap::class, 'initBlade');
        $initBlade->invoke(null);

        $loadRoutes = new \ReflectionMethod(Bootstrap::class, 'loadRoutes');
        $loadRoutes->setAccessible(true);
        $loadRoutes->invoke(null);
    }

    protected function tearDown(): void
    {
        putenv('PHPUNIT_TEST');
        parent::tearDown();
    }

    /**
     * Match a route and execute it exactly as Engine::_start does
     * (dispatcher->execute with the matched, string-typed params).
     */
    private function dispatchRoute(string $method, string $url): string
    {
        $request = new \flight\net\Request();
        $request->url = $url;
        $request->method = $method;
        $request->query = new \flight\util\Collection([]);

        $engine = \Flight::app();
        $loaderProp = (new \ReflectionClass($engine))->getProperty('loader');
        $loader = $loaderProp->getValue($engine);
        $instancesProp = (new \ReflectionClass($loader))->getProperty('instances');
        $instances = $instancesProp->getValue($loader);
        $instances['request'] = $request;
        $instancesProp->setValue($loader, $instances);

        $route = \Flight::router()->route($request);
        $this->assertNotFalse($route, "$method $url must match a route");
        $this->assertSame(
            'string',
            gettype($route->params['id'] ?? null),
            'Flight hands route params to controllers as strings'
        );

        \Flight::response()->status(200)->clearBody();

        $dispatcherProp = (new \ReflectionClass($engine))->getProperty('dispatcher');
        $dispatcher = $dispatcherProp->getValue($engine);

        ob_start();
        $dispatcher->execute($route->callback, $route->params);
        return (string) ob_get_clean();
    }

    public function test_page_edit_route_renders_with_a_string_id_param()
    {
        $page = Page::create([
            'title' => 'Dispatch Check Page',
            'slug' => 'dispatch-check-page',
            'type' => 'page',
            'status' => 'draft',
            'content_json' => '[]',
        ]);

        try {
            $output = $this->dispatchRoute('GET', '/admin/pages/' . $page->id . '/edit');

            $this->assertSame(200, \Flight::response()->status(), 'the edit route must not 500 on the string id param');
            $this->assertStringNotContainsString('TypeError', $output);
            $this->assertStringContainsString('mini-editor.js', $output, 'the rendered edit page must load the mini editor');
        } finally {
            $page->delete();
        }
    }
}
