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
use phpbb\profilefields\manager as profilefields_manager;
use phpbb\request\request_interface;
use phpbb\template\template;
use phpbb\user;
use phpbbseo\framework\Context\EntitySeoContext;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Serves topic SEO URLs (e.g. /topic/{slug}-{id}/ and /topic/{slug}-{id}/page/{page}/)
 * natively through phpBB's Symfony front controller (app.php) with full ACL, visibility,
 * password-forum, poll, attachments, print view, quickreply, and event parity with viewtopic.php.
 */
class TopicController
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
		private readonly profilefields_manager $profileFieldsManager,
		private readonly EntitySeoContext $entityContext,
		private readonly SeoControllerHelper $seoHelper,
		private readonly string $rootPath,
		private readonly string $phpExt
	) {
	}

	public function handle(int $id, ?int $page = null): Response
	{
		$this->seoHelper->includeDisplayFunctions();
		$this->seoHelper->includeBbcode();
		$this->seoHelper->includeUserFunctions();

		$topic_id = $id;
		$forum_id = $this->request->variable('f', 0);
		$post_id = $this->request->variable('p', 0);
		$view = $this->request->variable('view', '');

		$this->request->overwrite('t', $topic_id, request_interface::GET);
		$this->request->overwrite('t', $topic_id, request_interface::REQUEST);

		$default_sort_days = (!empty($this->user->data['user_post_show_days'])) ? (int) $this->user->data['user_post_show_days'] : 0;
		$default_sort_key = (!empty($this->user->data['user_post_sortby_type'])) ? (string) $this->user->data['user_post_sortby_type'] : 't';
		$default_sort_dir = (!empty($this->user->data['user_post_sortby_dir'])) ? (string) $this->user->data['user_post_sortby_dir'] : 'a';

		$sort_days = $this->request->variable('st', $default_sort_days);
		$sort_key = $this->request->variable('sk', $default_sort_key);
		$sort_dir = $this->request->variable('sd', $default_sort_dir);
		$update = $this->request->is_set('vote');

		$hilit_words = $this->request->variable('hilit', '', true);

		// Fetch topic + forum data
		$sql_array = [
			'SELECT' => 't.*, f.*',
			'FROM'   => [FORUMS_TABLE => 'f'],
		];

		if ($this->user->data['is_registered']) {
			$sql_array['SELECT'] .= ', tw.notify_status, bm.topic_id as bookmarked';
			$sql_array['LEFT_JOIN'] = [
				[
					'FROM' => [TOPICS_WATCH_TABLE => 'tw'],
					'ON'   => 'tw.user_id = ' . (int) $this->user->data['user_id'] . ' AND t.topic_id = tw.topic_id',
				],
				[
					'FROM' => [BOOKMARKS_TABLE => 'bm'],
					'ON'   => 'bm.user_id = ' . (int) $this->user->data['user_id'] . ' AND t.topic_id = bm.topic_id',
				],
			];

			if ($this->config['load_db_lastread']) {
				$sql_array['SELECT'] .= ', tt.mark_time, ft.mark_time as forum_mark_time';
				$sql_array['LEFT_JOIN'][] = [
					'FROM' => [TOPICS_TRACK_TABLE => 'tt'],
					'ON'   => 'tt.user_id = ' . (int) $this->user->data['user_id'] . ' AND t.topic_id = tt.topic_id',
				];
				$sql_array['LEFT_JOIN'][] = [
					'FROM' => [FORUMS_TRACK_TABLE => 'ft'],
					'ON'   => 'ft.user_id = ' . (int) $this->user->data['user_id'] . ' AND t.forum_id = ft.forum_id',
				];
			}
		}

		$sql_array['WHERE'] = "t.topic_id = $topic_id AND f.forum_id = t.forum_id";
		$sql_array['FROM'][TOPICS_TABLE] = 't';

		$sql = $this->db->sql_build_query('SELECT', $sql_array);
		$result = $this->db->sql_query($sql);
		$topic_data = $this->db->sql_fetchrow($result);
		$this->db->sql_freeresult($result);

		if (!$topic_data) {
			$this->user->add_lang('viewtopic');
			trigger_error('NO_TOPIC');
		}

		$forum_id = (int) $topic_data['forum_id'];
		$topic_id = (int) $topic_data['topic_id'];

		// Trigger forum_id override event just like core viewtopic.php
		$vars = ['topic_data', 'forum_id', 'topic_id', 'post_id', 'view'];
		extract($this->seoHelper->dispatchCoreEvent($this->dispatcher, 'core.viewtopic_modify_forum_id', compact($vars)));

		// Load viewtopic language
		if ((int) $topic_data['forum_style'] > 0 && !$this->config['override_user_style'] && (int) $topic_data['forum_style'] !== (int) $this->user->style['style_id']) {
			$this->user->setup('viewtopic', (int) $topic_data['forum_style']);
		} else {
			$this->user->add_lang('viewtopic');
		}

		// Visibility & permission checks BEFORE any canonical redirect or slug disclosure
		if (!$this->contentVisibility->is_visible('topic', $forum_id, $topic_data)) {
			trigger_error('NO_TOPIC');
		}

		if (!$this->auth->acl_get('f_read', $forum_id)) {
			if ((int) $this->user->data['user_id'] !== ANONYMOUS) {
				send_status_line(403, 'Forbidden');
				trigger_error('SORRY_AUTH_READ');
			}
			login_box('', $this->user->lang['LOGIN_VIEWFORUM']);
		}

		if ($topic_data['forum_password']) {
			login_forum_box($topic_data);
		}

		// Populate raw uncensored names in EntitySeoContext AFTER auth/password checks
		$rawForumName = (string) $topic_data['forum_name'];
		$rawTopicTitle = (string) $topic_data['topic_title'];
		$this->entityContext->setForums([$forum_id => $rawForumName]);
		$this->entityContext->setTopics([$topic_id => $rawTopicTitle]);
		$GLOBALS['forum_id'] = $forum_id;
		$GLOBALS['topic_id'] = $topic_id;
		$GLOBALS['topic_data'] = $topic_data;

		// Handle ?view=next / ?view=previous / ?view=unread
		if ($view === 'next' || $view === 'previous') {
			$sql = 'SELECT topic_id
				FROM ' . TOPICS_TABLE . '
				WHERE forum_id = ' . (int) $forum_id . '
					AND topic_last_post_time ' . ($view === 'next' ? '> ' : '< ') . (int) $topic_data['topic_last_post_time'] . '
					AND topic_moved_id = 0
					AND ' . $this->contentVisibility->get_visibility_sql('topic', $forum_id) . '
				ORDER BY topic_last_post_time ' . ($view === 'next' ? 'ASC' : 'DESC');
			$result = $this->db->sql_query_limit($sql, 1);
			$next_topic_id = (int) $this->db->sql_fetchfield('topic_id');
			$this->db->sql_freeresult($result);

			if (!$next_topic_id) {
				trigger_error(($view === 'next') ? 'NO_NEWER_TOPICS' : 'NO_OLDER_TOPICS');
			}
			redirect(append_sid("{$this->rootPath}viewtopic.{$this->phpExt}", "f=$forum_id&amp;t=$next_topic_id"));
		}

		if ($view === 'unread') {
			$topic_tracking_info = get_complete_topic_tracking($forum_id, $topic_id);
			$topic_last_read = $topic_tracking_info[$topic_id] ?? 0;

			$sql = 'SELECT post_id
				FROM ' . POSTS_TABLE . "
				WHERE topic_id = $topic_id
					AND " . $this->contentVisibility->get_visibility_sql('post', $forum_id) . "
					AND post_time > " . (int) $topic_last_read . '
				ORDER BY post_time ASC, post_id ASC';
			$result = $this->db->sql_query_limit($sql, 1);
			$row = $this->db->sql_fetchrow($result);
			$this->db->sql_freeresult($result);

			$unread_post_id = $row ? (int) $row['post_id'] : (int) $topic_data['topic_last_post_id'];
			redirect(append_sid("{$this->rootPath}viewtopic.{$this->phpExt}", "f=$forum_id&amp;t=$topic_id&amp;p=$unread_post_id") . '#p' . $unread_post_id);
		}

		// Canonical 301 check (skip on print view, highlight, custom sort, or post-specific view)
		if ($view !== 'print' && !$update && $hilit_words === '' && $sort_days === $default_sort_days && $sort_key === $default_sort_key && $sort_dir === $default_sort_dir && !$this->request->is_set('watch') && !$this->request->is_set('unwatch') && !$this->request->is_set('bookmark')) {
			$redirect = $this->seoHelper->checkCanonicalRedirect();
			if ($redirect !== null) {
				return $redirect;
			}
		}

		// Resolve start offset
		$posts_per_page = (int) $this->config['posts_per_page'];
		$start = $this->seoHelper->resolveStart($page, $posts_per_page);

		// If ?p= is supplied without explicit start/page, compute offset containing $post_id
		if ($post_id > 0 && $page === null && !$this->request->is_set('start')) {
			$sql = 'SELECT COUNT(post_id) AS prev_posts
				FROM ' . POSTS_TABLE . "
				WHERE topic_id = $topic_id
					AND post_time <= (SELECT post_time FROM " . POSTS_TABLE . " WHERE post_id = $post_id)
					AND " . $this->contentVisibility->get_visibility_sql('post', $forum_id);
			$result = $this->db->sql_query($sql);
			$prev_posts = (int) $this->db->sql_fetchfield('prev_posts');
			$this->db->sql_freeresult($result);
			if ($prev_posts > 0) {
				$start = (int) (floor(($prev_posts - 1) / max(1, $posts_per_page)) * $posts_per_page);
			}
		}

		$this->request->overwrite('start', $start, request_interface::GET);
		$this->request->overwrite('start', $start, request_interface::REQUEST);

		// Watch / bookmark actions
		$s_watching_topic = [
			'link'         => '',
			'link_toggle'  => '',
			'title'        => '',
			'title_toggle' => '',
			'is_watching'  => false,
		];
		if (($this->config['allow_topic_notify'] && ($this->user->data['is_registered'] && $this->auth->acl_get('f_subscribe', $forum_id)))) {
			$notify_status = isset($topic_data['notify_status']) ? $topic_data['notify_status'] : null;
			watch_topic_forum('topic', $s_watching_topic, (int) $this->user->data['user_id'], $forum_id, $topic_id, $notify_status, $start, $topic_data['topic_title']);
		}

		if ($this->request->is_set('bookmark') && $this->user->data['is_registered'] && $this->config['allow_bookmarks']) {
			if (check_link_hash($this->request->variable('hash', ''), "topic_$topic_id")) {
				if (!$topic_data['bookmarked']) {
					$sql = 'INSERT INTO ' . BOOKMARKS_TABLE . ' ' . $this->db->sql_build_array('INSERT', [
						'user_id'  => (int) $this->user->data['user_id'],
						'topic_id' => $topic_id,
					]);
					$this->db->sql_query($sql);
				} else {
					$sql = 'DELETE FROM ' . BOOKMARKS_TABLE . '
						WHERE user_id = ' . (int) $this->user->data['user_id'] . '
							AND topic_id = ' . (int) $topic_id;
					$this->db->sql_query($sql);
				}
				meta_refresh(3, append_sid("{$this->rootPath}viewtopic.{$this->phpExt}", "f=$forum_id&amp;t=$topic_id&amp;start=$start"));
				trigger_error(($topic_data['bookmarked'] ? $this->user->lang['BOOKMARK_REMOVED'] : $this->user->lang['BOOKMARK_ADDED']) . '<br /><br />' . sprintf($this->user->lang['RETURN_TOPIC'], '<a href="' . append_sid("{$this->rootPath}viewtopic.{$this->phpExt}", "f=$forum_id&amp;t=$topic_id&amp;start=$start") . '">', '</a>'));
			}
		}

		// Censor topic title for UI rendering (never affects EntitySeoContext)
		$topic_data['topic_title'] = censor_text((string) $topic_data['topic_title']);

		$total_posts = (int) $this->contentVisibility->get_count('topic_posts', $topic_data, $forum_id);

		// Sort controls
		$limit_days = [0 => $this->user->lang['ALL_POSTS'], 1 => $this->user->lang['1_DAY'], 7 => $this->user->lang['7_DAYS'], 14 => $this->user->lang['2_WEEKS'], 30 => $this->user->lang['1_MONTH'], 90 => $this->user->lang['3_MONTHS'], 180 => $this->user->lang['6_MONTHS'], 365 => $this->user->lang['1_YEAR']];
		$sort_by_text = ['a' => $this->user->lang['AUTHOR'], 't' => $this->user->lang['POST_TIME'], 's' => $this->user->lang['SUBJECT']];
		$sort_by_sql = ['a' => ['u.username_clean', 'p.post_id'], 't' => ['p.post_time', 'p.post_id'], 's' => ['p.post_subject', 'p.post_id']];

		$s_limit_days = $s_sort_key = $s_sort_dir = $u_sort_param = '';
		gen_sort_selects($limit_days, $sort_by_text, $sort_days, $sort_key, $sort_dir, $s_limit_days, $s_sort_key, $s_sort_dir, $u_sort_param, $default_sort_days, $default_sort_key, $default_sort_dir);

		$sql_limit_time = '';
		if ($sort_days) {
			$min_post_time = time() - ($sort_days * 86400);
			$sql = 'SELECT COUNT(post_id) AS num_posts
				FROM ' . POSTS_TABLE . "
				WHERE topic_id = $topic_id
					AND post_time >= $min_post_time
					AND " . $this->contentVisibility->get_visibility_sql('post', $forum_id);
			$result = $this->db->sql_query($sql);
			$total_posts = (int) $this->db->sql_fetchfield('num_posts');
			$this->db->sql_freeresult($result);
			$sql_limit_time = "AND p.post_time >= $min_post_time";
		}

		$start = $this->pagination->validate_start($start, $posts_per_page, $total_posts);

		// Forum rules & breadcrumbs
		generate_forum_nav($topic_data);
		generate_forum_rules($topic_data);

		$viewtopic_url = append_sid("{$this->rootPath}viewtopic.{$this->phpExt}", "f=$forum_id&amp;t=$topic_id" . ($start ? "&amp;start=$start" : '') . (strlen($u_sort_param) ? "&amp;$u_sort_param" : ''));
		$base_url = append_sid("{$this->rootPath}viewtopic.{$this->phpExt}", "f=$forum_id&amp;t=$topic_id" . (strlen($u_sort_param) ? "&amp;$u_sort_param" : ''));
		$this->pagination->generate_template_pagination($base_url, 'pagination', 'start', $total_posts, $posts_per_page, $start);

		// Poll handling
		if (!empty($topic_data['poll_start'])) {
			$sql = 'SELECT o.*, p.bbcode_bitfield, p.bbcode_uid
				FROM ' . POLL_OPTIONS_TABLE . ' o, ' . POSTS_TABLE . " p
				WHERE o.topic_id = $topic_id
					AND p.post_id = " . (int) $topic_data['topic_first_post_id'] . '
					AND p.topic_id = o.topic_id
				ORDER BY o.poll_option_id';
			$result = $this->db->sql_query($sql);
			$poll_info = [];
			while ($row = $this->db->sql_fetchrow($result)) {
				$poll_info[] = $row;
			}
			$this->db->sql_freeresult($result);

			$cur_voted_id = [];
			if ($this->user->data['is_registered']) {
				$sql = 'SELECT poll_option_id FROM ' . POLL_VOTES_TABLE . ' WHERE topic_id = ' . (int) $topic_id . ' AND vote_user_id = ' . (int) $this->user->data['user_id'];
				$result = $this->db->sql_query($sql);
				while ($row = $this->db->sql_fetchrow($result)) {
					$cur_voted_id[] = (int) $row['poll_option_id'];
				}
				$this->db->sql_freeresult($result);
			} else {
				$cookie_name = $this->config['cookie_name'] . '_poll_' . $topic_id;
				if ($this->request->is_set($cookie_name, request_interface::COOKIE)) {
					$cur_voted_id = array_map('intval', explode(',', $this->request->variable($cookie_name, '', false, request_interface::COOKIE)));
				}
			}

			$s_can_vote = ($this->auth->acl_get('f_vote', $forum_id)
				&& (($topic_data['poll_length'] != 0 && $topic_data['poll_start'] + $topic_data['poll_length'] > time()) || $topic_data['poll_length'] == 0)
				&& (int) $topic_data['topic_status'] !== ITEM_LOCKED
				&& (int) $topic_data['forum_status'] !== ITEM_LOCKED
				&& (empty($cur_voted_id) || ($this->auth->acl_get('f_votechg', $forum_id) && $topic_data['poll_vote_change'])));
			$s_display_results = (!$s_can_vote || ($s_can_vote && !empty($cur_voted_id)) || $view === 'viewpoll');

			$poll_total = 0;
			$poll_most = 0;
			foreach ($poll_info as $poll_option) {
				$poll_total += (int) $poll_option['poll_option_total'];
				$poll_most = max($poll_most, (int) $poll_option['poll_option_total']);
			}

			$parse_flags = ($poll_info[0]['bbcode_bitfield'] ? OPTION_FLAG_BBCODE : 0) | OPTION_FLAG_SMILIES;
			$poll_title = generate_text_for_display($topic_data['poll_title'], $poll_info[0]['bbcode_uid'] ?? '', $poll_info[0]['bbcode_bitfield'] ?? '', $parse_flags, true);

			foreach ($poll_info as $poll_option) {
				$option_pct = ($poll_total > 0) ? ((int) $poll_option['poll_option_total'] / $poll_total) : 0;
				$option_pct_txt = sprintf('%.1d%%', round($option_pct * 100));
				$this->template->assign_block_vars('poll_option', [
					'POLL_OPTION_ID'      => (int) $poll_option['poll_option_id'],
					'POLL_OPTION_CAPTION' => generate_text_for_display($poll_option['poll_option_text'], $poll_option['bbcode_uid'] ?? '', $poll_option['bbcode_bitfield'] ?? '', $parse_flags, true),
					'POLL_OPTION_RESULT'  => (int) $poll_option['poll_option_total'],
					'POLL_OPTION_PERCENT' => $option_pct_txt,
					'POLL_OPTION_PERCENT_REL' => ($poll_most > 0) ? sprintf('%.1d%%', round(((int) $poll_option['poll_option_total'] / $poll_most) * 100)) : '0%',
					'POLL_OPTION_PCT'     => round($option_pct * 100),
					'POLL_OPTION_WIDTH'   => round($option_pct * 250),
					'POLL_OPTION_VOTED'   => in_array((int) $poll_option['poll_option_id'], $cur_voted_id, true),
					'POLL_OPTION_MOST_VOTES' => ((int) $poll_option['poll_option_total'] === $poll_most && $poll_most > 0),
				]);
			}

			$this->template->assign_vars([
				'POLL_QUESTION'       => $poll_title,
				'TOTAL_VOTES'         => $poll_total,
				'POLL_LEFT_CAP_IMG'   => $this->user->img('poll_left'),
				'POLL_RIGHT_CAP_IMG'  => $this->user->img('poll_right'),
				'POLL_CENTER_IMG'     => $this->user->img('poll_center'),
				'L_MAX_VOTES'         => $this->user->lang('MAX_OPTIONS_SELECT', (int) $topic_data['poll_max_options']),
				'L_POLL_LENGTH'       => ($topic_data['poll_length']) ? sprintf($this->user->lang[($topic_data['poll_start'] + $topic_data['poll_length'] > time()) ? 'POLL_RUN_TILL' : 'POLL_ENDED_AT'], $this->user->format_date((int) ($topic_data['poll_start'] + $topic_data['poll_length']))) : '',
				'S_HAS_POLL'          => true,
				'S_CAN_VOTE'          => $s_can_vote,
				'S_DISPLAY_RESULTS'   => $s_display_results,
				'S_IS_MULTI_CHOICE'   => ((int) $topic_data['poll_max_options'] > 1),
				'S_POLL_ACTION'       => $viewtopic_url,
				'U_VIEW_RESULTS'      => $viewtopic_url . '&amp;view=viewpoll',
			]);
		}

		// Query post IDs
		$sql_sort_order = implode(' ' . ($sort_dir === 'd' ? 'DESC' : 'ASC') . ', ', $sort_by_sql[$sort_key] ?? ['p.post_time', 'p.post_id']) . ' ' . ($sort_dir === 'd' ? 'DESC' : 'ASC');
		$post_list = [];
		$sql = 'SELECT p.post_id
			FROM ' . POSTS_TABLE . ' p' . (($sort_key === 'a') ? ', ' . USERS_TABLE . ' u' : '') . "
			WHERE p.topic_id = $topic_id
				" . (($sort_key === 'a') ? 'AND u.user_id = p.poster_id' : '') . '
				AND ' . $this->contentVisibility->get_visibility_sql('post', $forum_id, 'p.') . "
				$sql_limit_time
			ORDER BY $sql_sort_order";
		$result = $this->db->sql_query_limit($sql, ($view === 'print' ? $total_posts : $posts_per_page), ($view === 'print' ? 0 : $start));
		while ($row = $this->db->sql_fetchrow($result)) {
			$post_list[] = (int) $row['post_id'];
		}
		$this->db->sql_freeresult($result);

		if (empty($post_list)) {
			if ($sort_days) {
				trigger_error('NO_POSTS_TIME_FRAME');
			}
			trigger_error('NO_TOPIC');
		}

		// Fetch full post & author rows
		$rowset = $user_cache = $id_cache = $attach_list = $attachments = [];
		$has_unapproved_attachments = $has_approved_attachments = false;

		$sql_ary = [
			'SELECT' => 'u.*, z.friend, z.foe, p.*',
			'FROM'   => [USERS_TABLE => 'u', POSTS_TABLE => 'p'],
			'LEFT_JOIN' => [
				[
					'FROM' => [ZEBRA_TABLE => 'z'],
					'ON'   => 'z.user_id = ' . (int) $this->user->data['user_id'] . ' AND z.zebra_id = p.poster_id',
				],
			],
			'WHERE' => $this->db->sql_in_set('p.post_id', $post_list) . ' AND u.user_id = p.poster_id',
		];

		$vars = ['sql_ary', 'post_list', 'topic_data', 'forum_id'];
		extract($this->seoHelper->dispatchCoreEvent($this->dispatcher, 'core.viewtopic_get_post_data', compact($vars)));

		$sql = $this->db->sql_build_query('SELECT', $sql_ary);
		$result = $this->db->sql_query($sql);

		$now = $this->user->create_datetime();
		$now = phpbb_gmgetdate($now->getTimestamp() + $now->getOffset());
		$ranks = $this->cache->obtain_ranks();

		while ($row = $this->db->sql_fetchrow($result)) {
			$poster_id = (int) $row['poster_id'];
			if ($row['post_attachment'] && $this->config['allow_attachments']) {
				$attach_list[] = (int) $row['post_id'];
				if ((int) $row['post_visibility'] === ITEM_UNAPPROVED) {
					$has_unapproved_attachments = true;
				} elseif ((int) $row['post_visibility'] === ITEM_APPROVED) {
					$has_approved_attachments = true;
				}
			}

			$rowset_data = [
				'hide_post'           => ($row['foe'] && $view !== 'show'),
				'post_id'             => (int) $row['post_id'],
				'post_time'           => (int) $row['post_time'],
				'user_id'             => $poster_id,
				'username'            => $row['username'],
				'user_colour'         => $row['user_colour'],
				'topic_id'            => (int) $row['topic_id'],
				'forum_id'            => (int) $row['forum_id'],
				'post_subject'        => $row['post_subject'],
				'post_edit_count'     => (int) $row['post_edit_count'],
				'post_edit_time'      => (int) $row['post_edit_time'],
				'post_edit_reason'    => $row['post_edit_reason'],
				'post_edit_user'      => (int) $row['post_edit_user'],
				'post_edit_locked'    => (int) $row['post_edit_locked'],
				'post_delete_time'    => (int) $row['post_delete_time'],
				'post_delete_reason'  => $row['post_delete_reason'],
				'post_delete_user'    => (int) $row['post_delete_user'],
				'post_visibility'     => (int) $row['post_visibility'],
				'post_text'           => $row['post_text'],
				'bbcode_uid'          => $row['bbcode_uid'],
				'bbcode_bitfield'     => $row['bbcode_bitfield'],
				'enable_bbcode'       => (bool) $row['enable_bbcode'],
				'enable_smilies'      => (bool) $row['enable_smilies'],
				'enable_magic_url'    => (bool) $row['enable_magic_url'],
				'enable_sig'          => (bool) $row['enable_sig'],
				'post_username'       => $row['post_username'],
				'icon_id'             => (int) $row['icon_id'],
				'post_attachment'     => (int) $row['post_attachment'],
				'post_reported'       => (int) $row['post_reported'],
				'friend'              => (int) $row['friend'],
				'foe'                 => (int) $row['foe'],
			];

			$vars = ['rowset_data', 'row'];
			extract($this->seoHelper->dispatchCoreEvent($this->dispatcher, 'core.viewtopic_post_rowset_data', compact($vars)));
			$rowset[(int) $row['post_id']] = $rowset_data;

			if (!isset($user_cache[$poster_id])) {
				if ($poster_id === ANONYMOUS) {
					$user_cache_data = [
						'user_type'         => USER_IGNORE,
						'joined'            => '',
						'posts'             => '',
						'sig'               => '',
						'sig_bbcode_uid'    => '',
						'sig_bbcode_bitfield' => '',
						'online'            => false,
						'avatar'            => '',
						'rank_title'        => '',
						'rank_image'        => '',
						'rank_image_src'    => '',
						'pm'                => '',
						'email'             => '',
						'jabber'            => '',
						'search'            => '',
						'age'               => '',
						'username'          => $row['username'],
						'user_colour'       => $row['user_colour'],
						'contact_user'      => '',
						'warnings'          => 0,
						'allow_pm'          => 0,
					];
					$vars = ['user_cache_data', 'poster_id', 'row'];
					extract($this->seoHelper->dispatchCoreEvent($this->dispatcher, 'core.viewtopic_cache_guest_data', compact($vars)));
					$user_cache[$poster_id] = $user_cache_data;
				} else {
					$id_cache[] = $poster_id;
					$user_sig = '';
					if ($row['enable_sig'] && $row['user_sig'] && $this->auth->acl_get('u_sig') && $this->config['allow_sig']) {
						$user_sig = censor_text((string) $row['user_sig']);
					}
					$user_rank_data = phpbb_get_user_rank($row, (int) $row['user_posts']);

					$age = '';
					if ($this->config['allow_birthdays'] && !empty($row['user_birthday'])) {
						$bday = explode('-', $row['user_birthday']);
						if (count($bday) === 3 && (int) $bday[2]) {
							$diff = $now['mon'] - (int) $bday[1];
							if ($diff === 0) {
								$diff = ($now['mday'] - (int) $bday[0]) < 0 ? 1 : 0;
							} else {
								$diff = ($diff < 0) ? 1 : 0;
							}
							$age = max(0, (int) ($now['year'] - (int) $bday[2] - $diff));
						}
					}

					$user_cache_data = [
						'user_type'         => (int) $row['user_type'],
						'user_inactive_reason' => (int) $row['user_inactive_reason'],
						'joined'            => $this->user->format_date((int) $row['user_regdate']),
						'posts'             => (int) $row['user_posts'],
						'warnings'          => isset($row['user_warnings']) ? (int) $row['user_warnings'] : 0,
						'sig'               => $user_sig,
						'sig_bbcode_uid'    => $row['user_sig_bbcode_uid'],
						'sig_bbcode_bitfield' => $row['user_sig_bbcode_bitfield'],
						'viewonline'        => (int) $row['user_allow_viewonline'],
						'allow_pm'          => (int) $row['user_allow_pm'],
						'avatar'            => ($this->user->optionget('viewavatars')) ? phpbb_get_user_avatar($row) : '',
						'age'               => $age,
						'rank_title'        => $user_rank_data['title'],
						'rank_image'        => $user_rank_data['img'],
						'rank_image_src'    => $user_rank_data['img_src'],
						'username'          => $row['username'],
						'user_colour'       => $row['user_colour'],
						'contact_user'      => $this->user->lang('CONTACT_USER', get_username_string('username', $poster_id, $row['username'], $row['user_colour'], $row['post_username'])),
						'online'            => false,
						'search'            => ($this->config['load_search'] && $this->auth->acl_get('u_search')) ? append_sid("{$this->rootPath}search.{$this->phpExt}", "author_id=$poster_id&amp;sr=posts") : '',
						'author_full'       => get_username_string('full', $poster_id, $row['username'], $row['user_colour']),
						'author_colour'     => get_username_string('colour', $poster_id, $row['username'], $row['user_colour']),
						'author_username'   => get_username_string('username', $poster_id, $row['username'], $row['user_colour']),
						'author_profile'    => get_username_string('profile', $poster_id, $row['username'], $row['user_colour']),
					];
					$vars = ['user_cache_data', 'poster_id', 'row'];
					extract($this->seoHelper->dispatchCoreEvent($this->dispatcher, 'core.viewtopic_cache_user_data', compact($vars)));
					$user_cache[$poster_id] = $user_cache_data;
				}
			}
		}
		$this->db->sql_freeresult($result);

		// Fetch custom profile fields
		$profile_fields_cache = [];
		if ($this->config['load_cpf_viewtopic'] && !empty($id_cache)) {
			$profile_fields_cache = $this->profileFieldsManager->grab_profile_fields_data($id_cache);
		}

		// Pull attachments if allowed
		if (!empty($attach_list)) {
			if ($this->auth->acl_get('u_download') && $this->auth->acl_get('f_download', $forum_id)) {
				$sql = 'SELECT * FROM ' . ATTACHMENTS_TABLE . '
					WHERE ' . $this->db->sql_in_set('post_msg_id', $attach_list) . '
						AND in_message = 0
					ORDER BY attach_id DESC, post_msg_id ASC';
				$result = $this->db->sql_query($sql);
				while ($row = $this->db->sql_fetchrow($result)) {
					$attachments[(int) $row['post_msg_id']][] = $row;
				}
				$this->db->sql_freeresult($result);
			}
		}

		$highlight_match = $highlight = '';
		if ($hilit_words) {
			$highlight_match = phpbb_clean_search_string($hilit_words);
			$highlight = urlencode($highlight_match);
			$highlight_match = str_replace('\*', '\w+?', preg_quote($highlight_match, '#'));
			$highlight_match = preg_replace('#(?<=^|\s)\\\\w\+\?(?=\s|$)#', '\w+?', $highlight_match);
			$highlight_match = str_replace(' ', '|', $highlight_match);
		}

		// Assign topic header template variables
		$this->template->assign_vars([
			'FORUM_ID'        => $forum_id,
			'FORUM_NAME'      => $topic_data['forum_name'],
			'FORUM_DESC'      => generate_text_for_display($topic_data['forum_desc'], $topic_data['forum_desc_uid'], $topic_data['forum_desc_bitfield'], $topic_data['forum_desc_options']),
			'TOPIC_ID'        => $topic_id,
			'TOPIC_TITLE'     => $topic_data['topic_title'],
			'TOPIC_POSTER'    => (int) $topic_data['topic_poster'],
			'TOPIC_AUTHOR_FULL' => get_username_string('full', (int) $topic_data['topic_poster'], $topic_data['topic_first_poster_name'], $topic_data['topic_first_poster_colour']),
			'TOTAL_POSTS'     => $this->user->lang('VIEW_TOPIC_POSTS', $total_posts),
			'L_RETURN_TO_FORUM' => $this->user->lang('RETURN_TO', $topic_data['forum_name']),
			'U_TOPIC'         => $viewtopic_url,
			'U_FORUM'         => append_sid("{$this->rootPath}viewforum.{$this->phpExt}", "f=$forum_id"),
			'U_VIEW_TOPIC'    => $viewtopic_url,
			'U_VIEW_FORUM'    => append_sid("{$this->rootPath}viewforum.{$this->phpExt}", "f=$forum_id"),
			'U_VIEW_OLDER_TOPIC' => append_sid("{$this->rootPath}viewtopic.{$this->phpExt}", "f=$forum_id&amp;t=$topic_id&amp;view=previous"),
			'U_VIEW_NEWER_TOPIC' => append_sid("{$this->rootPath}viewtopic.{$this->phpExt}", "f=$forum_id&amp;t=$topic_id&amp;view=next"),
			'U_PRINT_TOPIC'   => ($this->auth->acl_get('f_print', $forum_id)) ? append_sid("{$this->rootPath}viewtopic.{$this->phpExt}", "f=$forum_id&amp;t=$topic_id&amp;view=print") : '',
			'U_EMAIL_TOPIC'   => ($this->auth->acl_get('f_email', $forum_id) && $this->config['email_enable']) ? append_sid("{$this->rootPath}memberlist.{$this->phpExt}", "mode=email&amp;t=$topic_id") : '',
			'U_WATCH_TOPIC'   => $s_watching_topic['link'],
			'U_WATCH_TOPIC_TOGGLE' => $s_watching_topic['link_toggle'],
			'S_WATCH_TOPIC_TITLE' => $s_watching_topic['title'],
			'S_WATCH_TOPIC_TOGGLE' => $s_watching_topic['title_toggle'],
			'S_WATCHING_TOPIC' => $s_watching_topic['is_watching'],
			'U_BOOKMARK_TOPIC' => ($this->user->data['is_registered'] && $this->config['allow_bookmarks']) ? append_sid("{$this->rootPath}viewtopic.{$this->phpExt}", "f=$forum_id&amp;t=$topic_id&amp;bookmark=1&amp;hash=" . generate_link_hash("topic_$topic_id")) : '',
			'S_BOOKMARKED_TOPIC' => !empty($topic_data['bookmarked']),
			'L_BOOKMARK_TOPIC' => (!empty($topic_data['bookmarked'])) ? $this->user->lang['BOOKMARK_TOPIC_REMOVE'] : $this->user->lang['BOOKMARK_TOPIC'],
			'L_BOOKMARK_TOPIC_EXPLAIN' => $this->user->lang['BOOKMARK_TOPIC_EXPLAIN'] ?? '',
			'U_POST_NEW_TOPIC' => ($this->auth->acl_get('f_post', $forum_id) || (int) $this->user->data['user_id'] === ANONYMOUS) ? append_sid("{$this->rootPath}posting.{$this->phpExt}", "mode=post&amp;f=$forum_id") : '',
			'U_POST_REPLY_TOPIC' => ($this->auth->acl_get('f_reply', $forum_id) || (int) $this->user->data['user_id'] === ANONYMOUS) ? append_sid("{$this->rootPath}posting.{$this->phpExt}", "mode=reply&amp;f=$forum_id&amp;t=$topic_id") : '',
			'U_MCP'           => ($this->auth->acl_get('m_', $forum_id)) ? append_sid("{$this->rootPath}mcp.{$this->phpExt}", "i=main&amp;mode=topic_view&amp;f=$forum_id&amp;t=$topic_id" . ($start ? "&amp;start=$start" : ''), true, $this->user->session_id) : '',
			'U_SEARCH_TOPIC'  => ($this->auth->acl_get('f_search', $forum_id)) ? append_sid("{$this->rootPath}search.{$this->phpExt}", "t=$topic_id") : '',
			'S_TOPIC_ACTION'  => $viewtopic_url,
			'S_SELECT_SORT_DIR' => $s_sort_dir,
			'S_SELECT_SORT_KEY' => $s_sort_key,
			'S_SELECT_SORT_DAYS' => $s_limit_days,
			'S_SINGLE_MODERATOR' => false,
			'S_DISPLAY_POST_INFO' => ($this->auth->acl_get('f_post', $forum_id) || (int) $this->user->data['user_id'] === ANONYMOUS),
			'S_DISPLAY_REPLY_INFO' => ($this->auth->acl_get('f_reply', $forum_id) || (int) $this->user->data['user_id'] === ANONYMOUS),
			'S_IS_LOCKED'     => ((int) $topic_data['topic_status'] === ITEM_LOCKED || (int) $topic_data['forum_status'] === ITEM_LOCKED),
			'S_DISPLAY_SEARCHBOX' => ($this->auth->acl_get('u_search') && $this->auth->acl_get('f_search', $forum_id) && $this->config['load_search']),
			'S_SEARCHBOX_ACTION' => append_sid("{$this->rootPath}search.{$this->phpExt}"),
			'S_SEARCH_LOCAL_HIDDEN_FIELDS' => build_hidden_fields(['t' => $topic_id, 'sf' => 'msgonly']),
			'S_VIEWTOPIC'     => true,
			'U_CANONICAL'     => generate_board_url() . '/' . append_sid("viewtopic.{$this->phpExt}", "f=$forum_id&amp;t=$topic_id" . ($start ? "&amp;start=$start" : ''), true, ''),
			'POST_IMG'        => ((int) $topic_data['forum_status'] === ITEM_LOCKED) ? $this->user->img('button_topic_locked', 'FORUM_LOCKED') : $this->user->img('button_topic_new', 'POST_NEW_TOPIC'),
			'REPLY_IMG'       => ((int) $topic_data['topic_status'] === ITEM_LOCKED || (int) $topic_data['forum_status'] === ITEM_LOCKED) ? $this->user->img('button_topic_locked', 'TOPIC_LOCKED') : $this->user->img('button_topic_reply', 'REPLY_TO_TOPIC'),
			'EDIT_IMG'        => $this->user->img('icon_post_edit', 'EDIT_POST'),
			'DELETE_IMG'      => $this->user->img('icon_post_delete', 'DELETE_POST'),
			'INFO_IMG'        => $this->user->img('icon_post_info', 'VIEW_INFO'),
			'PROFILE_IMG'     => $this->user->img('icon_user_profile', 'READ_PROFILE'),
			'SEARCH_IMG'      => $this->user->img('icon_user_search', 'SEARCH_USER_POSTS'),
			'PM_IMG'          => $this->user->img('icon_contact_pm', 'SEND_PRIVATE_MESSAGE'),
			'EMAIL_IMG'       => $this->user->img('icon_contact_email', 'SEND_EMAIL'),
			'QUOTE_IMG'       => $this->user->img('icon_post_quote', 'REPLY_WITH_QUOTE'),
			'REPORT_IMG'      => $this->user->img('icon_post_report', 'REPORT_POST'),
			'WARN_IMG'        => $this->user->img('icon_user_warn', 'WARN_USER'),
		]);

		// Quick Reply
		$s_quick_reply = false;
		if ($this->user->data['is_registered'] && $this->config['allow_quick_reply'] && ((int) $topic_data['forum_flags'] & FORUM_FLAG_QUICK_REPLY) && $this->auth->acl_get('f_reply', $forum_id)) {
			if ((int) $topic_data['forum_status'] === ITEM_UNLOCKED && (int) $topic_data['topic_status'] === ITEM_UNLOCKED) {
				$s_quick_reply = true;
			}
		}
		if ($s_quick_reply) {
			add_form_key('posting');
			$qr_hidden_fields = [
				'topic_cur_post_id' => (int) $topic_data['topic_last_post_id'],
				'lastclick'         => time(),
				'topic_id'          => $topic_id,
				'forum_id'          => $forum_id,
			];
			$this->template->assign_vars([
				'S_QUICK_REPLY'    => true,
				'U_QR_ACTION'      => append_sid("{$this->rootPath}posting.{$this->phpExt}", "mode=reply&amp;f=$forum_id&amp;t=$topic_id"),
				'QR_HIDDEN_FIELDS' => build_hidden_fields($qr_hidden_fields),
				'SUBJECT'          => 'Re: ' . censor_text((string) $topic_data['topic_title']),
			]);
		}

		// Render posts
		$icons = $this->cache->obtain_icons();
		$max_post_time = 0;

		foreach ($post_list as $i => $pid) {
			if (!isset($rowset[$pid])) {
				continue;
			}
			$row = &$rowset[$pid];
			$poster_id = (int) $row['user_id'];
			$max_post_time = max($max_post_time, (int) $row['post_time']);

			$parse_flags = ($row['bbcode_bitfield'] ? OPTION_FLAG_BBCODE : 0) | OPTION_FLAG_SMILIES;
			$message = generate_text_for_display($row['post_text'], $row['bbcode_uid'], $row['bbcode_bitfield'], $parse_flags, true);

			if (!empty($attachments[$pid])) {
				$display_notice = false;
				parse_attachments($forum_id, $message, $attachments[$pid], $update_count_dummy);
			}

			if ($highlight_match) {
				$message = preg_replace('#(?!<.*)(?<!\w)(' . $highlight_match . ')(?!\w|[^<>]*(?:</s(?:cript|tyle))?>)#is', '<span class="posthilit">\1</span>', $message);
			}

			$user_sig = '';
			if (!empty($user_cache[$poster_id]['sig'])) {
				$sig_flags = ($user_cache[$poster_id]['sig_bbcode_bitfield'] ? OPTION_FLAG_BBCODE : 0) | OPTION_FLAG_SMILIES;
				$user_sig = generate_text_for_display($user_cache[$poster_id]['sig'], $user_cache[$poster_id]['sig_bbcode_uid'], $user_cache[$poster_id]['sig_bbcode_bitfield'], $sig_flags, true);
			}

			$edit_allowed = ($this->user->data['is_registered'] && ($this->auth->acl_get('m_edit', $forum_id) || ((int) $this->user->data['user_id'] === $poster_id && $this->auth->acl_get('f_edit', $forum_id) && !$row['post_edit_locked'])));
			$quote_allowed = ($this->auth->acl_get('m_edit', $forum_id) || ($this->auth->acl_get('f_reply', $forum_id) && ((int) $topic_data['topic_status'] === ITEM_UNLOCKED || $this->auth->acl_get('m_lock', $forum_id))));
			$delete_allowed = ($this->user->data['is_registered'] && ($this->auth->acl_get('m_delete', $forum_id) || ((int) $this->user->data['user_id'] === $poster_id && $this->auth->acl_get('f_delete', $forum_id))));

			$post_row = [
				'POST_AUTHOR_FULL'   => ($poster_id !== ANONYMOUS) ? $user_cache[$poster_id]['author_full'] : get_username_string('full', $poster_id, $row['username'], $row['user_colour'], $row['post_username']),
				'POST_AUTHOR_COLOUR' => ($poster_id !== ANONYMOUS) ? $user_cache[$poster_id]['author_colour'] : get_username_string('colour', $poster_id, $row['username'], $row['user_colour'], $row['post_username']),
				'POST_AUTHOR'        => ($poster_id !== ANONYMOUS) ? $user_cache[$poster_id]['author_username'] : get_username_string('username', $poster_id, $row['username'], $row['user_colour'], $row['post_username']),
				'U_POST_AUTHOR'      => ($poster_id !== ANONYMOUS) ? $user_cache[$poster_id]['author_profile'] : get_username_string('profile', $poster_id, $row['username'], $row['user_colour'], $row['post_username']),

				'RANK_TITLE'         => $user_cache[$poster_id]['rank_title'] ?? '',
				'RANK_IMG'           => $user_cache[$poster_id]['rank_image'] ?? '',
				'RANK_IMG_SRC'       => $user_cache[$poster_id]['rank_image_src'] ?? '',
				'POSTER_JOINED'      => $user_cache[$poster_id]['joined'] ?? '',
				'POSTER_POSTS'       => $user_cache[$poster_id]['posts'] ?? '',
				'POSTER_AVATAR'      => $user_cache[$poster_id]['avatar'] ?? '',
				'POSTER_AGE'         => $user_cache[$poster_id]['age'] ?? '',

				'POST_DATE'          => $this->user->format_date((int) $row['post_time'], false, ($view === 'print')),
				'POST_DATE_RFC3339'  => gmdate(DATE_RFC3339, (int) $row['post_time']),
				'POST_SUBJECT'       => censor_text((string) $row['post_subject']),
				'MESSAGE'            => $message,
				'SIGNATURE'          => $user_sig,

				'MINI_POST_IMG'      => $this->user->img('icon_post_target', 'POST'),
				'POST_ICON_IMG'      => ($topic_data['enable_icons'] && !empty($icons[$row['icon_id']])) ? $icons[$row['icon_id']]['img'] : '',
				'POST_ICON_IMG_WIDTH'=> ($topic_data['enable_icons'] && !empty($icons[$row['icon_id']])) ? $icons[$row['icon_id']]['width'] : '',
				'POST_ICON_IMG_HEIGHT'=> ($topic_data['enable_icons'] && !empty($icons[$row['icon_id']])) ? $icons[$row['icon_id']]['height'] : '',

				'U_EDIT'             => ($edit_allowed) ? append_sid("{$this->rootPath}posting.{$this->phpExt}", "mode=edit&amp;f=$forum_id&amp;p=$pid") : '',
				'U_QUOTE'            => ($quote_allowed) ? append_sid("{$this->rootPath}posting.{$this->phpExt}", "mode=quote&amp;f=$forum_id&amp;p=$pid") : '',
				'U_DELETE'           => ($delete_allowed) ? append_sid("{$this->rootPath}posting.{$this->phpExt}", "mode=delete&amp;f=$forum_id&amp;p=$pid") : '',
				'U_INFO'             => ($this->auth->acl_get('m_info', $forum_id)) ? append_sid("{$this->rootPath}mcp.{$this->phpExt}", "i=main&amp;mode=post_details&amp;f=$forum_id&amp;p=$pid", true, $this->user->session_id) : '',
				'U_REPORT'           => ($this->auth->acl_get('f_report', $forum_id)) ? append_sid("{$this->rootPath}report.{$this->phpExt}", "f=$forum_id&amp;p=$pid") : '',
				'U_MINI_POST'        => append_sid("{$this->rootPath}viewtopic.{$this->phpExt}", "p=$pid") . '#p' . $pid,
				'POST_ID'            => $pid,
				'POST_NUMBER'        => $i + $start + 1,

				'S_FIRST_POST'       => ($pid === (int) $topic_data['topic_first_post_id']),
				'S_FIRST_UNREAD'     => false,
				'S_POST_UNAPPROVED'  => ((int) $row['post_visibility'] === ITEM_UNAPPROVED),
				'S_POST_DELETED'     => ((int) $row['post_visibility'] === ITEM_DELETED),
				'S_POST_REPORTED'    => ((int) $row['post_reported'] && $this->auth->acl_get('m_report', $forum_id)),
				'S_IGNORE_POST'      => $row['hide_post'],
				'S_FRIEND'           => (bool) $row['friend'],
				'S_HAS_ATTACHMENTS'  => !empty($attachments[$pid]),
			];

			$cp_row = [];
			if ($poster_id !== ANONYMOUS && !empty($profile_fields_cache[$poster_id])) {
				$cp_row = $this->profileFieldsManager->generate_profile_fields_template_data($profile_fields_cache[$poster_id]);
				$post_row = array_merge($post_row, $cp_row['row']);
			}

			$post_attachments = $attachments[$pid] ?? [];
			$user_poster_data = $user_cache[$poster_id] ?? [];
			$vars = ['row', 'poster_id', 'post_row', 'cp_row', 'post_attachments', 'user_poster_data'];
			extract($this->seoHelper->dispatchCoreEvent($this->dispatcher, 'core.viewtopic_modify_post_row', compact($vars)));

			$this->template->assign_block_vars('postrow', $post_row);

			if (!empty($cp_row['blockrow'])) {
				foreach ($cp_row['blockrow'] as $field_data) {
					$this->template->assign_block_vars('postrow.custom_fields', $field_data);
				}
			}

			if (!empty($attachments[$pid])) {
				foreach ($attachments[$pid] as $attachment) {
					$this->template->assign_block_vars('postrow.attachment', [
						'DISPLAY_ATTACHMENT' => $attachment,
					]);
				}
			}

			$vars = ['row', 'poster_id', 'post_row', 'topic_data'];
			extract($this->seoHelper->dispatchCoreEvent($this->dispatcher, 'core.viewtopic_post_row_after', compact($vars)));
		}

		// Update topic view counter and read tracking
		if (!isset($this->user->data['is_bot']) || !$this->user->data['is_bot']) {
			$sql = 'UPDATE ' . TOPICS_TABLE . '
				SET topic_views = topic_views + 1, topic_last_view_time = ' . time() . "
				WHERE topic_id = $topic_id";
			$this->db->sql_query($sql);
		}

		if ($max_post_time > 0) {
			markread('topic', $forum_id, $topic_id, $max_post_time);
		}

		make_jumpbox(append_sid("{$this->rootPath}viewforum.{$this->phpExt}"), $forum_id);

		$page_title = $topic_data['topic_title'] . ($start ? ' - ' . sprintf($this->user->lang['PAGE_TITLE_NUMBER'], (int) ($start / max(1, $posts_per_page)) + 1) : '');
		$vars = ['page_title', 'topic_data', 'forum_id', 'start', 'post_list'];
		extract($this->seoHelper->dispatchCoreEvent($this->dispatcher, 'core.viewtopic_modify_page_title', compact($vars)));

		$template_file = ($view === 'print' && $this->auth->acl_get('f_print', $forum_id)) ? 'viewtopic_print.html' : 'viewtopic_body.html';

		return $this->helper->render($template_file, $page_title, 200, true, $forum_id);
	}
}
