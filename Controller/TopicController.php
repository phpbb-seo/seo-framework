<?php
declare(strict_types=1);

namespace phpbbseo\framework\Controller;

use phpbb\config\config;
use phpbb\request\request_interface;
use phpbb\user;
use Symfony\Component\HttpFoundation\Response;

/**
 * Serves topic SEO URLs (e.g. /topic/{slug}-{id}/ and /topic/{slug}-{id}/page/{page}/)
 * natively through phpBB's Symfony front controller (app.php) by delegating execution
 * directly to core viewtopic for 100% parity across ACL, polls, moderation tools,
 * signatures, read tracking, shadow topic checks, and all core events.
 */
class TopicController
{
	public function __construct(
		private readonly user $user,
		private readonly config $config,
		private readonly request_interface $request,
		private readonly SeoControllerHelper $seoHelper,
		private readonly CorePageDelegate $coreDelegate,
		private readonly string $phpExt = 'php'
	) {
	}

	public function handle(int $id, ?int $page = null): Response
	{
		$this->request->overwrite('t', $id, request_interface::GET);
		$this->request->overwrite('t', $id, request_interface::REQUEST);

		$postsPerPage = max(1, (int) $this->config['posts_per_page']);
		$start = $this->seoHelper->resolveStart($page, $postsPerPage);

		if ($start > 0 || $page !== null) {
			$this->request->overwrite('start', $start, request_interface::GET);
			$this->request->overwrite('start', $start, request_interface::REQUEST);
		}

		$script = 'viewtopic.' . $this->phpExt;
		$this->coreDelegate->syncUserPage($this->user, $script, [
			't'     => $id,
			'start' => $start > 0 ? $start : null,
			'p'     => $this->request->variable('p', 0) ?: null,
			'view'  => $this->request->variable('view', '') ?: null,
		]);

		return $this->coreDelegate->execute($script);
	}
}
