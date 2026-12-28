<?php
declare(strict_types=1);

namespace phpbbseo\framework\Controller;

use phpbb\auth\auth;
use phpbb\config\config;
use phpbb\content_visibility;
use phpbb\db\driver\driver_interface;
use phpbb\request\request_interface;
use phpbb\user;
use phpbbseo\framework\Canonical\CanonicalResolver;
use phpbbseo\framework\Configuration\ConfigurationProvider;
use phpbbseo\framework\Context\EntitySeoContext;
use phpbbseo\framework\Redirect\UrlSafetyValidator;
use phpbbseo\framework\Rewrite\PermalinkRewriteProfile;
use phpbbseo\framework\Rewrite\PublicResourceUrlResolver;
use phpbbseo\framework\Rewrite\SlugRepository;
use phpbbseo\framework\Url\PaginationResolver;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Handles HTTP 301 permanent redirects for previously active permalink patterns
 * and legacy Ultimate SEO URL (USU) links, enforcing full permission checks before revealing any slug.
 */
class LegacyRedirectController
{
	public function __construct(
		private readonly driver_interface $db,
		private readonly auth $auth,
		private readonly user $user,
		private readonly config $config,
		private readonly request_interface $request,
		private readonly content_visibility $contentVisibility,
		private readonly ConfigurationProvider $configProvider,
		private readonly EntitySeoContext $entityContext,
		private readonly SlugRepository $slugRepository,
		private readonly PermalinkRewriteProfile $permalinkProfile,
		private readonly PublicResourceUrlResolver $urlResolver,
		private readonly UrlSafetyValidator $urlSafetyValidator,
		private readonly PaginationResolver $paginationResolver,
		private readonly string $rootPath,
		private readonly string $phpExt
	) {
	}

	/**
	 * Redirects a previously configured permalink pattern URL to the current canonical URL.
	 */
	public function redirectPattern(string $_seo_resource, int $id, ?int $page = null): Response
	{
		$start = 0;
		if ($page !== null && $page > 1) {
			$perPage = ($_seo_resource === 'forum')
				? (int) ($this->config['topics_per_page'] ?? 50)
				: (int) ($this->config['posts_per_page'] ?? 20);
			$start = $this->paginationResolver->pageToStart($page, max(1, $perPage));
		}

		return $this->redirectResource($_seo_resource, $id, $start);
	}

	/**
	 * Redirects a legacy Ultimate SEO URL (USU) route to the active canonical URL.
	 */
	public function redirectUsu(string $_seo_resource, int $id, ?int $start = null): Response
	{
		if (!$this->configProvider->isLegacyUsuEnabled()) {
			throw new NotFoundHttpException();
		}

		return $this->redirectResource($_seo_resource, $id, (int) ($start ?? 0));
	}

	private function redirectResource(string $resource, int $id, int $start): Response
	{
		if ($id <= 0) {
			throw new NotFoundHttpException();
		}

		$targetUrl = null;
		switch ($resource) {
			case 'topic':
				if ($this->isTopicReadable($id)) {
					$slugs = $this->slugRepository->fetchSlugsBatch('topic', [$id]);
					if (!empty($slugs)) {
						$this->entityContext->setTopics($slugs);
					}
					$targetUrl = $this->urlResolver->resolve('viewtopic.php', $start > 0 ? ['t' => $id, 'start' => $start] : ['t' => $id], false);
				} else {
					// Never reveal private topic slug: forward to native viewtopic so phpBB enforces auth/login
					$targetUrl = append_sid("{$this->rootPath}viewtopic.{$this->phpExt}", $start > 0 ? ['t' => $id, 'start' => $start] : ['t' => $id], false);
				}
				break;

			case 'forum':
				if ($this->isForumReadable($id)) {
					$slugs = $this->slugRepository->fetchSlugsBatch('forum', [$id]);
					if (!empty($slugs)) {
						$this->entityContext->setForums($slugs);
					}
					$targetUrl = $this->urlResolver->resolve('viewforum.php', $start > 0 ? ['f' => $id, 'start' => $start] : ['f' => $id], false);
				} else {
					$targetUrl = append_sid("{$this->rootPath}viewforum.{$this->phpExt}", $start > 0 ? ['f' => $id, 'start' => $start] : ['f' => $id], false);
				}
				break;

			case 'post':
				$batch = $this->slugRepository->fetchPostTopicDataBatch([$id]);
				if (!empty($batch['mappings'])) {
					$this->entityContext->setPostToTopic($batch['mappings']);
					$this->entityContext->setPostPositions($batch['positions']);
					$topicId = $batch['mappings'][$id];
					$slugs = $this->slugRepository->fetchSlugsBatch('topic', [$topicId]);
					$this->entityContext->setTopics($slugs);
					$targetUrl = $this->urlResolver->resolve('viewtopic.php', ['p' => $id], false);
					if ($targetUrl !== null && !str_contains($targetUrl, '#p')) {
						$targetUrl .= '#p' . $id;
					}
				} else {
					$targetUrl = append_sid("{$this->rootPath}viewtopic.{$this->phpExt}", ['p' => $id], false) . '#p' . $id;
				}
				break;

			case 'member':
				if ($this->auth->acl_gets('u_viewprofile', 'a_user', 'a_useradd', 'a_userdel')) {
					$slugs = $this->slugRepository->fetchSlugsBatch('member', [$id]);
					if (!empty($slugs)) {
						$this->entityContext->setMembers($slugs);
					}
					$targetUrl = $this->urlResolver->resolve('memberlist.php', ['mode' => 'viewprofile', 'u' => $id], false);
				} else {
					$targetUrl = append_sid("{$this->rootPath}memberlist.{$this->phpExt}", ['mode' => 'viewprofile', 'u' => $id], false);
				}
				break;

			case 'group':
				$slugs = $this->slugRepository->fetchSlugsBatch('group', [$id]);
				if (!empty($slugs)) {
					$this->entityContext->setGroups($slugs);
					$targetUrl = $this->urlResolver->resolve('memberlist.php', ['mode' => 'group', 'g' => $id], false);
				} else {
					$targetUrl = append_sid("{$this->rootPath}memberlist.{$this->phpExt}", ['mode' => 'group', 'g' => $id], false);
				}
				break;
		}

		if ($targetUrl === null || $targetUrl === '') {
			throw new NotFoundHttpException();
		}

		$absoluteUrl = CanonicalResolver::buildAbsoluteUrl($targetUrl);
		$host = (string) $this->request->server('HTTP_HOST', '');
		if (!$this->urlSafetyValidator->isSafe($absoluteUrl, $host)) {
			throw new NotFoundHttpException();
		}

		return new RedirectResponse($absoluteUrl, Response::HTTP_MOVED_PERMANENTLY);
	}

	private function isTopicReadable(int $topicId): bool
	{
		$sql = 'SELECT t.forum_id, t.topic_visibility, t.topic_status, t.topic_poster, f.forum_password
			FROM ' . TOPICS_TABLE . ' t
			INNER JOIN ' . FORUMS_TABLE . ' f ON f.forum_id = t.forum_id
			WHERE t.topic_id = ' . (int) $topicId;
		$result = $this->db->sql_query_limit($sql, 1);
		$row = $this->db->sql_fetchrow($result);
		$this->db->sql_freeresult($result);

		if (!$row) {
			return false;
		}

		$movedStatus = defined('ITEM_MOVED') ? ITEM_MOVED : 2;
		if (isset($row['topic_status']) && (int) $row['topic_status'] === $movedStatus) {
			return false;
		}

		$forumId = (int) $row['forum_id'];
		if (!$this->auth->acl_get('f_read', $forumId)) {
			return false;
		}
		if (!$this->contentVisibility->is_visible('topic', $forumId, $row)) {
			return false;
		}

		return empty($row['forum_password']) || $this->hasForumPasswordAccess($forumId);
	}

	private function isForumReadable(int $forumId): bool
	{
		$sql = 'SELECT forum_id, forum_password FROM ' . FORUMS_TABLE . ' WHERE forum_id = ' . (int) $forumId;
		$result = $this->db->sql_query_limit($sql, 1);
		$row = $this->db->sql_fetchrow($result);
		$this->db->sql_freeresult($result);

		if (!$row || !$this->auth->acl_get('f_read', $forumId)) {
			return false;
		}

		return empty($row['forum_password']) || $this->hasForumPasswordAccess($forumId);
	}

	private function hasForumPasswordAccess(int $forumId): bool
	{
		$sql = 'SELECT forum_id
			FROM ' . FORUMS_ACCESS_TABLE . '
			WHERE forum_id = ' . (int) $forumId . '
				AND user_id = ' . (int) $this->user->data['user_id'] . "
				AND session_id = '" . $this->db->sql_escape((string) $this->user->session_id) . "'";
		$result = $this->db->sql_query_limit($sql, 1);
		$row = $this->db->sql_fetchrow($result);
		$this->db->sql_freeresult($result);

		return (bool) $row;
	}
}
