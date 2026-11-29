<?php
declare(strict_types=1);

namespace phpbbseo\framework\tests\Unit\Rewrite;

use PHPUnit\Framework\TestCase;
use phpbbseo\framework\Rewrite\PatternConflictDetector;
use phpbbseo\framework\Rewrite\RouteCacheCompiler;
use phpbbseo\framework\Rewrite\UrlPatternCompiler;

class RouteCacheCompilerTest extends TestCase
{
	private RouteCacheCompiler $compiler;

	protected function setUp(): void
	{
		$this->compiler = new RouteCacheCompiler(
			new UrlPatternCompiler(),
			new PatternConflictDetector(),
			''
		);
	}

	public function testCompileRoutesValidatesPatternsInMemoryWithoutWritingStoreDirectory(): void
	{
		$patterns = [
			'forum'      => '/forum/{slug}-{id}/',
			'forum_page' => '/forum/{slug}-{id}/page/{page}/',
			'topic'      => '/topic/{slug}-{id}/',
			'topic_page' => '/topic/{slug}-{id}/page/{page}/',
			'member'     => '/member/{slug}-{id}/',
			'group'      => '/group/{slug}-{id}/',
		];

		$routes = $this->compiler->compileAndWrite($patterns);

		$this->assertArrayHasKey('topic_page', $routes);
		$this->assertArrayHasKey('forum_page', $routes);
		$this->assertTrue($routes['topic_page']['is_page']);
		$this->assertSame('topic', $routes['topic_page']['resource']);
		$this->assertSame(1, preg_match($routes['topic_page']['regex'], '/topic/example-10/page/2/', $m));
		$this->assertSame('example', $m[1]);
		$this->assertSame('10', $m[2]);
		$this->assertSame('2', $m[3]);
	}
}
