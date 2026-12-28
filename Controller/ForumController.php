<?php
declare(strict_types=1);

namespace phpbbseo\framework\Controller;

use phpbb\config\config;
use phpbb\request\request_interface;
use phpbb\user;
use Symfony\Component\HttpFoundation\Response;

/**
 * Serves forum SEO URLs (e.g. /forum/{slug}-{id}/ and /forum/{slug}-{id}/page/{page}/)
 * natively through phpBB's Symfony front controller (app.php) by delegating execution
 * directly to core viewforum for 100% parity across ACL, shadow topic filtering,
 * link forum click tracking, subscriptions, forum permissions, and all core events.
 */
class ForumController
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
		$this->request->overwrite('f', $id, request_interface::GET);
		$this->request->overwrite('f', $id, request_interface::REQUEST);

		$topicsPerPage = max(1, (int) $this->config['topics_per_page']);
		$start = $this->seoHelper->resolveStart($page, $topicsPerPage);

		if ($start > 0 || $page !== null) {
			$this->request->overwrite('start', $start, request_interface::GET);
			$this->request->overwrite('start', $start, request_interface::REQUEST);
		}

		$script = 'viewforum.' . $this->phpExt;
		$this->coreDelegate->syncUserPage($this->user, $script, [
			'f'     => $id,
			'start' => $start > 0 ? $start : null,
		]);

		return $this->coreDelegate->execute($script);
	}
}
