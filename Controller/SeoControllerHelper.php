<?php
declare(strict_types=1);

namespace phpbbseo\framework\Controller;

use phpbb\config\config;
use phpbb\event\data as event_data;
use phpbb\event\dispatcher_interface;
use phpbb\request\request_interface;
use phpbbseo\framework\Canonical\CanonicalResolver;
use phpbbseo\framework\Context\EntitySeoContext;
use phpbbseo\framework\Context\RequestContextFactory;
use phpbbseo\framework\Redirect\RedirectResolver;
use phpbbseo\framework\Redirect\UrlSafetyValidator;
use Symfony\Component\HttpFoundation\RedirectResponse;

/**
 * Shared controller helper for SEO content controllers.
 * Centralizes safe phpBB include_once loading and post-authorization canonical 301 checks.
 */
class SeoControllerHelper
{
	public function __construct(
		private readonly RequestContextFactory $contextFactory,
		private readonly CanonicalResolver $canonicalResolver,
		private readonly RedirectResolver $redirectResolver,
		private readonly UrlSafetyValidator $urlSafetyValidator,
		private readonly request_interface $request,
		private readonly config $config,
		private readonly string $rootPath,
		private readonly string $phpExt,
		private readonly ?EntitySeoContext $entityContext = null
	) {
	}

	/**
	 * Safely loads core phpBB procedural include files once.
	 */
	public function includeDisplayFunctions(): void
	{
		if (!function_exists('display_forums')) {
			include_once $this->rootPath . 'includes/functions_display.' . $this->phpExt;
		}
	}

	public function includeBbcode(): void
	{
		if (!class_exists('bbcode')) {
			include_once $this->rootPath . 'includes/bbcode.' . $this->phpExt;
		}
	}

	public function includeUserFunctions(): void
	{
		if (!function_exists('phpbb_get_user_rank')) {
			include_once $this->rootPath . 'includes/functions_user.' . $this->phpExt;
		}
	}

	public function includeModuleFunctions(): void
	{
		if (!class_exists('p_master')) {
			include_once $this->rootPath . 'includes/functions_module.' . $this->phpExt;
		}
	}

	/**
	 * Computes start offset from route {page} or explicit query string 'start'.
	 */
	public function resolveStart(?int $page, int $perPage): int
	{
		$explicitStart = $this->request->variable('start', -1);
		if ($explicitStart >= 0) {
			return $explicitStart;
		}
		if ($page !== null && $page > 1 && $perPage > 0) {
			return ($page - 1) * $perPage;
		}
		return 0;
	}

	/**
	 * Evaluates canonical 301 redirect strictly AFTER authorization & visibility checks have passed.
	 */
	public function checkCanonicalRedirect(): ?RedirectResponse
	{
		$this->entityContext->markCanonicalCheckedByController();

		if ($this->request->is_ajax() || ($this->request->server('REQUEST_METHOD', 'GET') === 'POST')) {
			return null;
		}

		$context = $this->contextFactory->createFromPhpbbRequest($this->request);
		$canonicalUrl = $this->canonicalResolver->resolve($context);
		$decision = $this->redirectResolver->resolve($context, $canonicalUrl, $this->urlSafetyValidator);

		if ($decision !== null && $decision->targetUrl !== '') {
			return new RedirectResponse($decision->targetUrl, $decision->statusCode);
		}

		return null;
	}

	/**
	 * Dispatches a core phpBB event cleanly on behalf of native SEO controllers
	 * so installed third-party extensions remain 100% compatible.
	 *
	 * @param array<string, mixed> $data
	 * @return array<string, mixed>
	 */
	public function dispatchCoreEvent(dispatcher_interface $dispatcher, string $eventName, array $data = []): array
	{
		$event = new event_data($data);
		$dispatcher->dispatch($eventName, $event);
		return $event->get_data_filtered(array_keys($data));
	}
}
