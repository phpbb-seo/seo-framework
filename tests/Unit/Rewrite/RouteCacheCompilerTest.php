<?php
declare(strict_types=1);

namespace phpbbseo\framework\tests\Unit\Rewrite;

use PHPUnit\Framework\TestCase;
use phpbbseo\framework\Rewrite\PatternConflictDetector;
use phpbbseo\framework\Rewrite\RouteCacheCompiler;
use phpbbseo\framework\Rewrite\UrlPatternCompiler;

class RouteCacheCompilerTest extends TestCase
{
    private string $tempStoreDir;
    private RouteCacheCompiler $compiler;

    protected function setUp(): void
    {
        $this->tempStoreDir = sys_get_temp_dir() . '/seo_route_test_' . uniqid('', true) . '/';
        if (!is_dir($this->tempStoreDir)) {
            mkdir($this->tempStoreDir, 0777, true);
        }

        $patternCompiler = new UrlPatternCompiler();
        $conflictDetector = new PatternConflictDetector();

        $this->compiler = new RouteCacheCompiler(
            $patternCompiler,
            $conflictDetector,
            $this->tempStoreDir
        );
    }

    protected function tearDown(): void
    {
        $target = $this->tempStoreDir . 'compiled_routes.php';
        if (file_exists($target)) {
            unlink($target);
        }
        if (is_dir($this->tempStoreDir)) {
            rmdir($this->tempStoreDir);
        }
    }

    public function testCompileAndDumpGeneratesPaginationRoutes(): void
    {
        $patterns = [
            'forum'      => '/forum/{slug}-{id}/',
            'forum_page' => '/forum/{slug}-{id}/page/{page}/',
            'topic'      => '/topic/{slug}-{id}/',
            'topic_page' => '/topic/{slug}-{id}/page/{page}/',
            'member'     => '/member/{slug}-{id}/',
            'group'      => '/group/{slug}-{id}/',
        ];

        $this->compiler->compileAndDump($patterns);

        $targetFile = $this->tempStoreDir . 'compiled_routes.php';
        $this->assertFileExists($targetFile);

        if (!defined('IN_PHPBB')) {
            define('IN_PHPBB', true);
        }

        /** @var array<int, array<string, mixed>> $routes */
        $routes = include $targetFile;
        $this->assertIsArray($routes);

        // Verify page routes exist
        $pageRoutes = array_filter($routes, static fn($r) => !empty($r['is_page']));
        $this->assertNotEmpty($pageRoutes, 'Compiled routes must include pagination routes.');

        // Test matching topic page with slash style
        $matchedTopicPage = false;
        foreach ($routes as $route) {
            if ($route['resource'] === 'topic' && !empty($route['is_page'])) {
                if (preg_match($route['regex'], '/topic/example-10/page/2/', $matches)) {
                    $this->assertSame('example', $matches['slug']);
                    $this->assertSame('10', $matches['id']);
                    $this->assertSame('2', $matches['page']);
                    $matchedTopicPage = true;
                    break;
                }
            }
        }
        $this->assertTrue($matchedTopicPage, 'Route for /topic/example-10/page/2/ must match topic_page route.');

        // Test matching topic page with hyphen style (fallback)
        $matchedTopicHyphen = false;
        foreach ($routes as $route) {
            if ($route['resource'] === 'topic' && !empty($route['is_page'])) {
                if (preg_match($route['regex'], '/topic/example-10/page-2/', $matches)) {
                    $this->assertSame('example', $matches['slug']);
                    $this->assertSame('10', $matches['id']);
                    $this->assertSame('2', $matches['page']);
                    $matchedTopicHyphen = true;
                    break;
                }
            }
        }
        $this->assertTrue($matchedTopicHyphen, 'Route for /topic/example-10/page-2/ must match topic_page route.');
    }
}
