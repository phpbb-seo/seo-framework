<?php
declare(strict_types=1);

namespace phpbbseo\framework\Controller;

use phpbb\auth\auth;
use phpbb\cache\service as cache_service;
use phpbb\config\config;
use phpbb\content_visibility;
use phpbb\controller\helper as controller_helper;
use phpbb\db\driver\driver_interface;
use phpbb\event\dispatcher_interface;
use phpbb\pagination;
use phpbb\request\request_interface;
use phpbb\template\template;
use phpbb\user;
use phpbbseo\framework\Context\EntitySeoContext;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Serves forum SEO URLs (e.g. /forum/{slug}-{id}/ and /forum/{slug}-{id}/page/{page}/)
 * natively through phpBB's Symfony front controller (app.php) with full ACL,
 * password-forum, visibility, markread, sorting, and event parity with viewforum.php.
 */
class ForumController
{
	public function __construct(
		private readonly driver_interface $db,
		private readonly auth $auth,
		private readonly user $user,
		private readonly config $config,
		private readonly request_interface $request,
		private readonly template $template,
		private readonly dispatcher_interface $dispatcher,
		private readonly controller_helper $helper,
		private readonly pagination $pagination,
		private readonly content_visibility $contentVisibility,
		private readonly cache_service $cache,
		private readonly EntitySeoContext $entityContext,
		private readonly SeoControllerHelper $seoHelper,
		private readonly string $rootPath,
		private readonly string $phpExt
	) {
	}

	public function handle(int $id, ?int $page = null): Response
	{
		$this->seoHelper->includeDisplayFunctions();

		$forum_id = $id;
		$mark_read = $this->request->variable('mark', '');
		$mark_time = $this->request->variable('mark_time', 0);

		$sort_days = $this->request->variable('st', $this->request->variable('sort_days', 0));
		$sort_key = $this->request->variable('sk', $this->request->variable('sort_key', ''));
		$sort_dir = $this->request->variable('sd', $this->request->variable('sort_dir', ''));

		$this->request->overwrite('f', $forum_id, request_interface::GET);
		$this->request->overwrite('f', $forum_id, request_interface::REQUEST);

		// Fetch forum data identically to viewforum.php
		if (!$this->user->data['is_registered']) {
			$sql = 'SELECT * FROM ' . FORUMS_TABLE . ' WHERE forum_id = ' . (int) $forum_id;
		} else {
			$sql_array = [
				'SELECT' => 'f.*, fw.notify_status',
				'FROM'   => [FORUMS_TABLE => 'f'],
				'LEFT_JOIN' => [
					[
						'FROM' => [FORUMS_WATCH_TABLE => 'fw'],
						'ON'   => 'fw.forum_id = f.forum_id AND fw.user_id = ' . (int) $this->user->data['user_id'],
					],
				],
				'WHERE' => 'f.forum_id = ' . (int) $forum_id,
			];

			if ($this->config['load_db_lastread']) {
				$sql_array['SELECT'] .= ', ft.mark_time';
				$sql_array['LEFT_JOIN'][] = [
					'FROM' => [FORUMS_TRACK_TABLE => 'ft'],
					'ON'   => 'ft.user_id = ' . (int) $this->user->data['user_id'] . ' AND ft.forum_id = f.forum_id',
				];
			}

			$sql = $this->db->sql_build_query('SELECT', $sql_array);
		}

		$result = $this->db->sql_query($sql);
		$forum_data = $this->db->sql_fetchrow($result);
		$this->db->sql_freeresult($result);

		if (!$forum_data) {
			$this->user->add_lang('viewforum');
			trigger_error('NO_FORUM');
		}

		// Load viewforum language (preserving custom forum style only if strictly needed)
		if ((int) $forum_data['forum_style'] > 0 && !$this->config['override_user_style'] && (int) $forum_data['forum_style'] !== (int) $this->user->style['style_id']) {
			$this->user->setup('viewforum', (int) $forum_data['forum_style']);
		} else {
			$this->user->add_lang('viewforum');
		}

		// Check permission BEFORE any canonical redirect or slug disclosure
		if (!$this->auth->acl_gets('f_list', 'f_read', $forum_id) || ((int) $forum_data['forum_type'] === FORUM_LINK && $forum_data['forum_link'] && !$this->auth->acl_get('f_read', $forum_id))) {
			if ((int) $this->user->data['user_id'] !== ANONYMOUS) {
				send_status_line(403, 'Forbidden');
				trigger_error('SORRY_AUTH_READ');
			}
			login_box('', $this->user->lang['LOGIN_VIEWFORUM']);
		}

		if ($forum_data['forum_password']) {
			login_forum_box($forum_data);
		}

		if (!$this->auth->acl_get('f_read', $forum_id)) {
			send_status_line(403, 'Forbidden');
			trigger_error('NO_READ_ACCESS');
		}

		// Link forum handling
		if ((int) $forum_data['forum_type'] === FORUM_LINK) {
			if (!((int) $forum_data['forum_flags'] & FORUM_FLAG_LINK_TRACK)) {
				redirect($forum_data['forum_link']);
			}

			$sql = 'UPDATE ' . FORUMS_TABLE . '
				SET forum_clicks = forum_clicks + 1
				WHERE forum_id = ' . (int) $forum_id;
			$this->db->sql_query($sql);

			redirect($forum_data['forum_link']);
		}

		// Populate raw forum context & globals AFTER authorization succeeds
		$this->entityContext->setForums([$forum_id => (string) $forum_data['forum_name']]);
		$GLOBALS['forum_id'] = $forum_id;

		// Canonical 301 redirect check strictly AFTER authorization and password checks
		if ($mark_read === '' && $sort_days === 0 && $sort_key === '' && $sort_dir === '') {
			$redirect = $this->seoHelper->checkCanonicalRedirect();
			if ($redirect !== null) {
				return $redirect;
			}
		}

		// Determine start offset from route {page} or query string
		$topics_per_page = (int) $this->config['topics_per_page'];
		$start = $this->seoHelper->resolveStart($page, $topics_per_page);
		$this->request->overwrite('start', $start, request_interface::GET);
		$this->request->overwrite('start', $start, request_interface::REQUEST);

		// Handle markread
		$redirect_url = append_sid("{$this->rootPath}viewforum.{$this->phpExt}", "f=$forum_id");
		if ($mark_read === 'topics') {
			$token = $this->request->variable('hash', '');
			if (check_link_hash($token, 'global')) {
				markread('topics', [$forum_id], false, $mark_time);
			}

			if ($this->request->is_ajax()) {
				return new JsonResponse([
					'MESSAGE_TITLE' => $this->user->lang['INFORMATION'],
					'MESSAGE_TEXT'  => $this->user->lang['TOPICS_MARKED'],
					'success'       => true,
				]);
			}

			meta_refresh(3, $redirect_url);
			$message = $this->user->lang['TOPICS_MARKED'] . '<br /><br />' . sprintf($this->user->lang['RETURN_FORUM'], '<a href="' . $redirect_url . '">', '</a>');
			trigger_error($message);
		}

		// Handle forum watch / unwatch
		if ($this->request->is_set('watch') || $this->request->is_set('unwatch')) {
			$s_watching_forum = ['link' => '', 'link_toggle' => '', 'title' => '', 'title_toggle' => '', 'is_watching' => false];
			if ($this->config['allow_forum_notify'] && $this->auth->acl_get('f_subscribe', $forum_id)) {
				$notify_status = isset($forum_data['notify_status']) ? $forum_data['notify_status'] : null;
				watch_topic_forum('forum', $s_watching_forum, (int) $this->user->data['user_id'], $forum_id, 0, $notify_status, $start, $forum_data['forum_name']);
			}
		}

		// Display child forums & navigation
		$template_data = display_forums($forum_data, (bool) $this->config['load_moderators'], true);
		generate_forum_nav($forum_data);
		generate_forum_rules($forum_data);

		$moderators = [];
		if ($this->config['load_moderators']) {
			get_moderators($moderators, $forum_id);
		}

		$s_watching_forum = [
			'link'         => '',
			'link_toggle'  => '',
			'title'        => '',
			'title_toggle' => '',
			'is_watching'  => false,
		];

		if ($this->config['allow_forum_notify'] && $this->auth->acl_get('f_subscribe', $forum_id)) {
			$notify_status = isset($forum_data['notify_status']) ? $forum_data['notify_status'] : null;
			watch_topic_forum('forum', $s_watching_forum, (int) $this->user->data['user_id'], $forum_id, 0, $notify_status, $start, $forum_data['forum_name']);
		}

		// Sort ordering setup
		$default_sort_days = (!empty($this->user->data['user_topic_show_days'])) ? (int) $this->user->data['user_topic_show_days'] : 0;
		$default_sort_key = (!empty($this->user->data['user_topic_sortby_type'])) ? (string) $this->user->data['user_topic_sortby_type'] : 't';
		$default_sort_dir = (!empty($this->user->data['user_topic_sortby_dir'])) ? (string) $this->user->data['user_topic_sortby_dir'] : 'd';

		$sort_days = $this->request->variable('st', $default_sort_days);
		$sort_key = $this->request->variable('sk', $default_sort_key);
		$sort_dir = $this->request->variable('sd', $default_sort_dir);

		$limit_days = [
			0   => $this->user->lang['ALL_TOPICS'],
			1   => $this->user->lang['1_DAY'],
			7   => $this->user->lang['7_DAYS'],
			14  => $this->user->lang['2_WEEKS'],
			30  => $this->user->lang['1_MONTH'],
			90  => $this->user->lang['3_MONTHS'],
			180 => $this->user->lang['6_MONTHS'],
			365 => $this->user->lang['1_YEAR'],
		];
		$sort_by_text = [
			'a' => $this->user->lang['AUTHOR'],
			't' => $this->user->lang['POST_TIME'],
			'r' => $this->user->lang['REPLIES'],
			's' => $this->user->lang['SUBJECT'],
			'v' => $this->user->lang['VIEWS'],
		];
		$sort_by_sql = [
			'a' => 't.topic_first_poster_name',
			't' => ['t.topic_last_post_time', 't.topic_last_post_id'],
			'r' => ($this->auth->acl_get('m_approve', $forum_id) ? 't.topic_posts_approved + t.topic_posts_unapproved + t.topic_posts_softdeleted' : 't.topic_posts_approved'),
			's' => 'LOWER(t.topic_title)',
			'v' => 't.topic_views',
		];

		$s_limit_days = $s_sort_key = $s_sort_dir = $u_sort_param = '';
		gen_sort_selects($limit_days, $sort_by_text, $sort_days, $sort_key, $sort_dir, $s_limit_days, $s_sort_key, $s_sort_dir, $u_sort_param, $default_sort_days, $default_sort_key, $default_sort_dir);

		if ($sort_days) {
			$min_post_time = time() - ($sort_days * 86400);
			$sql = 'SELECT COUNT(topic_id) AS num_topics
				FROM ' . TOPICS_TABLE . "
				WHERE forum_id = $forum_id
					AND ((topic_type <> " . POST_GLOBAL . " AND topic_last_post_time >= $min_post_time)
					OR topic_type = " . POST_ANNOUNCE . ')
					AND ' . $this->contentVisibility->get_visibility_sql('topic', $forum_id);
			$result = $this->db->sql_query($sql);
			$topics_count = (int) $this->db->sql_fetchfield('num_topics');
			$this->db->sql_freeresult($result);

			$sql_limit_time = "AND t.topic_last_post_time >= $min_post_time";
			$s_sort_days = true;
		} else {
			$topics_count = (int) $this->contentVisibility->get_count('forum_topics', $forum_data, $forum_id);
			$sql_limit_time = '';
			$s_sort_days = false;
		}

		$start = $this->pagination->validate_start($start, $topics_per_page, $topics_count);

		if ($this->config['load_db_lastread'] && $this->user->data['is_registered']) {
			$sql_from = ' (' . TOPICS_TABLE . ' t LEFT JOIN ' . TOPICS_TRACK_TABLE . ' tt ON (tt.topic_id = t.topic_id AND tt.user_id = ' . (int) $this->user->data['user_id'] . '))';
			$sql_select = ', tt.mark_time';
		} else {
			$sql_from = TOPICS_TABLE . ' t';
			$sql_select = '';
		}

		if ($this->user->data['is_registered']) {
			$sql_from .= ' LEFT JOIN ' . TOPICS_POSTED_TABLE . ' tp ON (tp.topic_id = t.topic_id AND tp.user_id = ' . (int) $this->user->data['user_id'] . ')';
			$sql_select .= ', tp.topic_posted';
		}

		// Grab announcements
		$topic_list = $rowset = $announcement_list = [];
		$store_reverse = false;
		$sql_approved = ' AND ' . $this->contentVisibility->get_visibility_sql('topic', $forum_id, 't.');

		if ((int) $forum_data['forum_type'] === FORUM_POST) {
			$sql_ary = [
				'SELECT'    => 't.*' . $sql_select,
				'FROM'      => [TOPICS_TABLE => 't'],
				'LEFT_JOIN' => [],
				'WHERE'     => $this->db->sql_in_set('t.forum_id', [$forum_id, 0]) . ' AND t.topic_type IN (' . POST_ANNOUNCE . ', ' . POST_GLOBAL . ')' . $sql_approved,
				'ORDER_BY'  => 't.topic_time DESC',
			];
			if ($this->config['load_db_lastread'] && $this->user->data['is_registered']) {
				$sql_ary['LEFT_JOIN'][] = ['FROM' => [TOPICS_TRACK_TABLE => 'tt'], 'ON' => 'tt.topic_id = t.topic_id AND tt.user_id = ' . (int) $this->user->data['user_id']];
			}
			if ($this->user->data['is_registered']) {
				$sql_ary['LEFT_JOIN'][] = ['FROM' => [TOPICS_POSTED_TABLE => 'tp'], 'ON' => 'tp.topic_id = t.topic_id AND tp.user_id = ' . (int) $this->user->data['user_id']];
			}

			$sql = $this->db->sql_build_query('SELECT', $sql_ary);
			$result = $this->db->sql_query($sql);
			while ($row = $this->db->sql_fetchrow($result)) {
				$rowset[(int) $row['topic_id']] = $row;
				$announcement_list[] = (int) $row['topic_id'];
			}
			$this->db->sql_freeresult($result);
		}

		// Build order by
		if (is_array($sort_by_sql[$sort_key] ?? null)) {
			$sql_sort_order = implode(' ' . ($sort_dir === 'd' ? 'DESC' : 'ASC') . ', ', $sort_by_sql[$sort_key]) . ' ' . ($sort_dir === 'd' ? 'DESC' : 'ASC');
		} else {
			$sql_sort_order = ($sort_by_sql[$sort_key] ?? 't.topic_last_post_time') . ' ' . ($sort_dir === 'd' ? 'DESC' : 'ASC');
		}

		$sql_where = "t.forum_id = $forum_id
			AND t.topic_type NOT IN (" . POST_ANNOUNCE . ', ' . POST_GLOBAL . ")
			$sql_approved
			$sql_limit_time";

		$sql_sort_ary = [
			'SELECT'   => 't.topic_id',
			'FROM'     => [TOPICS_TABLE => 't'],
			'WHERE'    => $sql_where,
			'ORDER_BY' => 't.topic_type DESC, ' . $sql_sort_order,
		];

		$vars = ['sql_sort_ary', 'forum_data', 'sort_days', 'sort_key', 'sort_dir', 'start'];
		extract($this->seoHelper->dispatchCoreEvent($this->dispatcher, 'core.viewforum_get_topic_ids_data', compact($vars)));

		$sql_ids = $this->db->sql_build_query('SELECT', $sql_sort_ary);
		$result = $this->db->sql_query_limit($sql_ids, $topics_per_page, $start);
		while ($row = $this->db->sql_fetchrow($result)) {
			$topic_list[] = (int) $row['topic_id'];
		}
		$this->db->sql_freeresult($result);

		$shadow_topic_list = [];
		if (count($topic_list)) {
			$sql = 'SELECT t.*' . $sql_select . '
				FROM ' . $sql_from . '
				WHERE ' . $this->db->sql_in_set('t.topic_id', $topic_list);
			$result = $this->db->sql_query($sql);
			while ($row = $this->db->sql_fetchrow($result)) {
				$rowset[(int) $row['topic_id']] = $row;
				if ((int) $row['topic_status'] === ITEM_MOVED && !empty($row['topic_moved_id'])) {
					$shadow_topic_list[(int) $row['topic_moved_id']] = (int) $row['topic_id'];
				}
			}
			$this->db->sql_freeresult($result);
		}

		// Merge topic IDs list in proper display order
		$topic_list = array_merge($announcement_list, $topic_list);

		// Topic tracking info
		$topic_tracking_info = [];
		if ($this->config['load_db_lastread'] && $this->user->data['is_registered']) {
			$topic_tracking_info = get_topic_tracking($forum_id, $topic_list, $rowset, [$forum_id => $forum_data['mark_time'] ?? 0]);
		} else {
			$topic_tracking_info = get_complete_topic_tracking($forum_id, $topic_list);
		}

		// Post uncensored titles into EntitySeoContext for append_sid slug resolution
		$rawTopicsForContext = [];
		foreach ($rowset as $tid => $trow) {
			if (!empty($trow['topic_title'])) {
				$rawTopicsForContext[(int) $tid] = (string) $trow['topic_title'];
			}
		}
		if ($rawTopicsForContext !== []) {
			$this->entityContext->setTopics($rawTopicsForContext);
		}

		// Icons cache
		$icons = $this->cache->obtain_icons();

		// Assign forum-level template variables
		$s_is_postable = ((int) $forum_data['forum_type'] === FORUM_POST);
		$this->template->assign_vars([
			'MODERATORS'           => !empty($moderators[$forum_id]) ? implode($this->user->lang['COMMA_SEPARATOR'], $moderators[$forum_id]) : '',
			'POST_IMG'             => ((int) $forum_data['forum_status'] === ITEM_LOCKED) ? $this->user->img('button_topic_locked', 'FORUM_LOCKED') : $this->user->img('button_topic_new', 'POST_NEW_TOPIC'),
			'NEWEST_POST_IMG'      => $this->user->img('icon_topic_newest', 'VIEW_NEWEST_POST'),
			'LAST_POST_IMG'        => $this->user->img('icon_topic_latest', 'VIEW_LATEST_POST'),
			'FOLDER_IMG'           => $this->user->img('topic_read', 'NO_UNREAD_POSTS'),
			'FOLDER_UNREAD_IMG'    => $this->user->img('topic_unread', 'UNREAD_POSTS'),
			'FOLDER_HOT_IMG'       => $this->user->img('topic_read_hot', 'NO_UNREAD_POSTS_HOT'),
			'FOLDER_HOT_UNREAD_IMG'=> $this->user->img('topic_unread_hot', 'UNREAD_POSTS_HOT'),
			'FOLDER_LOCKED_IMG'    => $this->user->img('topic_read_locked', 'NO_UNREAD_POSTS_LOCKED'),
			'FOLDER_LOCKED_UNREAD_IMG' => $this->user->img('topic_unread_locked', 'UNREAD_POSTS_LOCKED'),
			'FOLDER_STICKY_IMG'    => $this->user->img('sticky_read', 'POST_STICKY'),
			'FOLDER_STICKY_UNREAD_IMG' => $this->user->img('sticky_unread', 'POST_STICKY'),
			'FOLDER_ANNOUNCE_IMG'  => $this->user->img('announce_read', 'POST_ANNOUNCEMENT'),
			'FOLDER_ANNOUNCE_UNREAD_IMG' => $this->user->img('announce_unread', 'POST_ANNOUNCEMENT'),
			'FOLDER_MOVED_IMG'     => $this->user->img('topic_moved', 'TOPIC_MOVED'),
			'REPORTED_IMG'         => $this->user->img('icon_topic_reported', 'TOPIC_REPORTED'),
			'UNAPPROVED_IMG'       => $this->user->img('icon_topic_unapproved', 'TOPIC_UNAPPROVED'),
			'DELETED_IMG'          => $this->user->img('icon_topic_deleted', 'TOPIC_DELETED'),
			'POLL_IMG'             => $this->user->img('icon_topic_poll', 'TOPIC_POLL'),
			'GOTO_PAGE_IMG'        => $this->user->img('icon_post_target', 'GOTO_PAGE'),

			'L_NO_TOPICS'          => ((int) $forum_data['forum_status'] === ITEM_LOCKED) ? $this->user->lang['POST_FORUM_LOCKED'] : $this->user->lang['NO_TOPICS'],

			'S_DISPLAY_POST_INFO'  => ($s_is_postable && ($this->auth->acl_get('f_post', $forum_id) || (int) $this->user->data['user_id'] === ANONYMOUS)),
			'S_IS_POSTABLE'        => $s_is_postable,
			'S_USER_CAN_POST'      => $this->auth->acl_get('f_post', $forum_id),
			'S_DISPLAY_ACTIVE'     => false,
			'S_SELECT_SORT_DIR'    => $s_sort_dir,
			'S_SELECT_SORT_KEY'    => $s_sort_key,
			'S_SELECT_SORT_DAYS'   => $s_limit_days,
			'S_TOPIC_ICONS'        => ($s_is_postable && count($icons) > 0),
			'S_WATCH_FORUM_LINK'   => $s_watching_forum['link'],
			'S_WATCH_FORUM_TITLE'  => $s_watching_forum['title'],
			'S_WATCHING_FORUM'     => $s_watching_forum['is_watching'],
			'S_FORUM_ACTION'       => append_sid("{$this->rootPath}viewforum.{$this->phpExt}", "f=$forum_id" . ($start ? "&amp;start=$start" : '')),
			'S_DISPLAY_SEARCHBOX'  => ($this->auth->acl_get('u_search') && $this->auth->acl_get('f_search', $forum_id) && $this->config['load_search']),
			'S_SEARCHBOX_ACTION'   => append_sid("{$this->rootPath}search.{$this->phpExt}"),
			'S_SEARCH_LOCAL_HIDDEN_FIELDS' => build_hidden_fields(['fid' => [$forum_id]]),
			'S_SINGLE_MODERATOR'   => !empty($moderators[$forum_id]) && count($moderators[$forum_id]) === 1,
			'S_IS_LOCKED'          => ((int) $forum_data['forum_status'] === ITEM_LOCKED),
			'S_VIEWFORUM'          => true,

			'U_MCP'                => ($this->auth->acl_get('m_', $forum_id)) ? append_sid("{$this->rootPath}mcp.{$this->phpExt}", "f=$forum_id&amp;i=main&amp;mode=forum_view", true, $this->user->session_id) : '',
			'U_POST_NEW_TOPIC'     => ($this->auth->acl_get('f_post', $forum_id) || (int) $this->user->data['user_id'] === ANONYMOUS) ? append_sid("{$this->rootPath}posting.{$this->phpExt}", "mode=post&amp;f=$forum_id") : '',
			'U_VIEW_FORUM'         => append_sid("{$this->rootPath}viewforum.{$this->phpExt}", "f=$forum_id" . ($start ? "&amp;start=$start" : '')),
			'U_CANONICAL'          => generate_board_url() . '/' . append_sid("viewforum.{$this->phpExt}", "f=$forum_id" . ($start ? "&amp;start=$start" : ''), true, ''),
			'U_MARK_TOPICS'        => ($this->user->data['is_registered'] || $this->config['load_anon_lastread']) ? append_sid("{$this->rootPath}viewforum.{$this->phpExt}", "hash=" . generate_link_hash('global') . "&amp;f=$forum_id&amp;mark=topics&amp;mark_time=" . time()) : '',
			'U_SEARCH_FORUM'       => append_sid("{$this->rootPath}search.{$this->phpExt}", "fid%5B%5D=$forum_id"),
		]);

		// Pagination
		$base_url = append_sid("{$this->rootPath}viewforum.{$this->phpExt}", "f=$forum_id" . (strlen($u_sort_param) ? "&amp;$u_sort_param" : ''));
		$this->pagination->generate_template_pagination($base_url, 'pagination', 'start', $topics_count, $topics_per_page, $start);

		$this->template->assign_vars([
			'TOTAL_TOPICS' => ($s_is_postable) ? $this->user->lang('VIEW_FORUM_TOPICS', $topics_count) : '',
		]);

		// Render topic rows
		$s_type_switch = 0;
		foreach ($topic_list as $topic_id) {
			if (!isset($rowset[$topic_id])) {
				continue;
			}
			$row = &$rowset[$topic_id];
			$topic_forum_id = ((int) $row['topic_type'] === POST_GLOBAL) ? $forum_id : (int) $row['forum_id'];

			$replies = $this->contentVisibility->get_count('topic_posts', $row, $topic_forum_id) - 1;
			if ((int) $row['topic_status'] === ITEM_MOVED) {
				$topic_id_link = (int) $row['topic_moved_id'];
				$unread_topic = false;
			} else {
				$topic_id_link = $topic_id;
				$unread_topic = isset($topic_tracking_info[$topic_id]) && ((int) $row['topic_last_post_time'] > (int) $topic_tracking_info[$topic_id]);
			}

			$folder_img = $folder_alt = $topic_type = '';
			topic_status($row, $replies, $unread_topic, $folder_img, $folder_alt, $topic_type);

			$view_topic_url_params = "f=$topic_forum_id&amp;t=$topic_id_link";
			$view_topic_url = append_sid("{$this->rootPath}viewtopic.{$this->phpExt}", $view_topic_url_params);

			$topic_unapproved = ((int) $row['topic_visibility'] === ITEM_UNAPPROVED && $this->auth->acl_get('m_approve', $topic_forum_id));
			$posts_unapproved = ((int) $row['topic_visibility'] === ITEM_APPROVED && (int) $row['topic_posts_unapproved'] > 0 && $this->auth->acl_get('m_approve', $topic_forum_id));
			$topic_deleted = ((int) $row['topic_visibility'] === ITEM_DELETED);

			$u_mcp_queue = ($topic_unapproved || $posts_unapproved) ? append_sid("{$this->rootPath}mcp.{$this->phpExt}", 'i=queue&amp;mode=' . ($topic_unapproved ? 'approve_details' : 'unapproved_posts') . "&amp;t=$topic_id", true, $this->user->session_id) : '';
			$u_mcp_queue = (!$u_mcp_queue && $topic_deleted) ? append_sid("{$this->rootPath}mcp.{$this->phpExt}", "i=queue&amp;mode=deleted_topics&amp;t=$topic_id", true, $this->user->session_id) : $u_mcp_queue;

			$s_type_switch_test = ((int) $row['topic_type'] === POST_ANNOUNCE || (int) $row['topic_type'] === POST_GLOBAL) ? 1 : 0;

			$topic_row = [
				'FORUM_ID'              => $topic_forum_id,
				'TOPIC_ID'              => $topic_id,
				'TOPIC_AUTHOR'          => get_username_string('username', (int) $row['topic_poster'], $row['topic_first_poster_name'], $row['topic_first_poster_colour']),
				'TOPIC_AUTHOR_COLOUR'   => get_username_string('colour', (int) $row['topic_poster'], $row['topic_first_poster_name'], $row['topic_first_poster_colour']),
				'TOPIC_AUTHOR_FULL'     => get_username_string('full', (int) $row['topic_poster'], $row['topic_first_poster_name'], $row['topic_first_poster_colour']),
				'FIRST_POST_TIME'       => $this->user->format_date((int) $row['topic_time']),
				'FIRST_POST_TIME_RFC3339' => gmdate(DATE_RFC3339, (int) $row['topic_time']),
				'LAST_POST_SUBJECT'     => censor_text((string) $row['topic_last_post_subject']),
				'LAST_POST_TIME'        => $this->user->format_date((int) $row['topic_last_post_time']),
				'LAST_POST_TIME_RFC3339' => gmdate(DATE_RFC3339, (int) $row['topic_last_post_time']),
				'LAST_VIEW_TIME'        => $this->user->format_date((int) $row['topic_last_view_time']),
				'LAST_POST_AUTHOR'      => get_username_string('username', (int) $row['topic_last_poster_id'], $row['topic_last_poster_name'], $row['topic_last_poster_colour']),
				'LAST_POST_AUTHOR_COLOUR' => get_username_string('colour', (int) $row['topic_last_poster_id'], $row['topic_last_poster_name'], $row['topic_last_poster_colour']),
				'LAST_POST_AUTHOR_FULL' => get_username_string('full', (int) $row['topic_last_poster_id'], $row['topic_last_poster_name'], $row['topic_last_poster_colour']),

				'REPLIES'               => $replies,
				'VIEWS'                 => (int) $row['topic_views'],
				'TOPIC_TITLE'           => censor_text((string) $row['topic_title']),
				'TOPIC_TYPE'            => $topic_type,
				'FORUM_NAME'            => (string) $forum_data['forum_name'],

				'TOPIC_IMG_STYLE'       => $folder_img,
				'TOPIC_FOLDER_IMG'      => $this->user->img($folder_img, $folder_alt),
				'TOPIC_FOLDER_IMG_ALT'  => $this->user->lang[$folder_alt] ?? '',

				'TOPIC_ICON_IMG'        => (!empty($icons[$row['icon_id']])) ? $icons[$row['icon_id']]['img'] : '',
				'TOPIC_ICON_IMG_WIDTH'  => (!empty($icons[$row['icon_id']])) ? $icons[$row['icon_id']]['width'] : '',
				'TOPIC_ICON_IMG_HEIGHT' => (!empty($icons[$row['icon_id']])) ? $icons[$row['icon_id']]['height'] : '',
				'ATTACH_ICON_IMG'       => ($this->auth->acl_get('u_download') && $this->auth->acl_get('f_download', $topic_forum_id) && $row['topic_attachment']) ? $this->user->img('icon_topic_attach', $this->user->lang['TOTAL_ATTACHMENTS']) : '',
				'UNAPPROVED_IMG'        => ($topic_unapproved || $posts_unapproved) ? $this->user->img('icon_topic_unapproved', ($topic_unapproved) ? 'TOPIC_UNAPPROVED' : 'POSTS_UNAPPROVED') : '',

				'S_TOPIC_TYPE'          => (int) $row['topic_type'],
				'S_USER_POSTED'         => (!empty($row['topic_posted'])),
				'S_UNREAD_TOPIC'        => $unread_topic,
				'S_TOPIC_REPORTED'      => (!empty($row['topic_reported']) && $this->auth->acl_get('m_report', $topic_forum_id)),
				'S_TOPIC_UNAPPROVED'    => $topic_unapproved,
				'S_POSTS_UNAPPROVED'    => $posts_unapproved,
				'S_TOPIC_DELETED'       => $topic_deleted,
				'S_HAS_POLL'            => (bool) $row['poll_start'],
				'S_POST_ANNOUNCE'       => ((int) $row['topic_type'] === POST_ANNOUNCE),
				'S_POST_GLOBAL'         => ((int) $row['topic_type'] === POST_GLOBAL),
				'S_POST_STICKY'         => ((int) $row['topic_type'] === POST_STICKY),
				'S_TOPIC_LOCKED'        => ((int) $row['topic_status'] === ITEM_LOCKED),
				'S_TOPIC_MOVED'         => ((int) $row['topic_status'] === ITEM_MOVED),

				'U_NEWEST_POST'         => append_sid("{$this->rootPath}viewtopic.{$this->phpExt}", $view_topic_url_params . '&amp;view=unread') . '#unread',
				'U_LAST_POST'           => append_sid("{$this->rootPath}viewtopic.{$this->phpExt}", $view_topic_url_params . '&amp;p=' . $row['topic_last_post_id']) . '#p' . $row['topic_last_post_id'],
				'U_LAST_POST_AUTHOR'    => get_username_string('profile', (int) $row['topic_last_poster_id'], $row['topic_last_poster_name'], $row['topic_last_poster_colour']),
				'U_TOPIC_AUTHOR'        => get_username_string('profile', (int) $row['topic_poster'], $row['topic_first_poster_name'], $row['topic_first_poster_colour']),
				'U_VIEW_TOPIC'          => $view_topic_url,
				'U_MCP_REPORT'          => append_sid("{$this->rootPath}mcp.{$this->phpExt}", 'i=reports&amp;mode=reports&amp;f=' . $topic_forum_id . '&amp;t=' . $topic_id, true, $this->user->session_id),
				'U_MCP_QUEUE'           => $u_mcp_queue,

				'S_TOPIC_TYPE_SWITCH'   => ($s_type_switch === $s_type_switch_test) ? -1 : $s_type_switch_test,
			];

			$vars = ['row', 'topic_row', 's_type_switch_test', 'topic_forum_id'];
			extract($this->seoHelper->dispatchCoreEvent($this->dispatcher, 'core.viewforum_modify_topicrow', compact($vars)));

			$this->template->assign_block_vars('topicrow', $topic_row);
			$this->pagination->generate_template_pagination($view_topic_url, 'topicrow.pagination', 'start', $replies + 1, (int) $this->config['posts_per_page'], 1, true, true);

			$s_type_switch = ((int) $row['topic_type'] === POST_ANNOUNCE || (int) $row['topic_type'] === POST_GLOBAL) ? 1 : 0;
		}

		make_jumpbox(append_sid("{$this->rootPath}viewforum.{$this->phpExt}"), $forum_id);

		$page_title = $forum_data['forum_name'] . ($start ? ' - ' . $this->user->lang('PAGE_TITLE_NUMBER', $this->pagination->get_on_page((int) $this->config['topics_per_page'], $start)) : '');

		$vars = ['page_title', 'forum_data', 'forum_id', 'start'];
		extract($this->seoHelper->dispatchCoreEvent($this->dispatcher, 'core.viewforum_modify_page_title', compact($vars)));

		$vars = ['forum_data', 'forum_id', 'page_title', 'start'];
		extract($this->seoHelper->dispatchCoreEvent($this->dispatcher, 'core.viewforum_generate_page_after', compact($vars)));

		return $this->helper->render('viewforum_body.html', $page_title, 200, true, $forum_id);
	}
}
