<?php
declare(strict_types=1);

namespace phpbbseo\framework\Controller;

use phpbb\auth\auth;
use phpbb\config\config;
use phpbb\controller\helper as controller_helper;
use phpbb\db\driver\driver_interface;
use phpbb\event\dispatcher_interface;
use phpbb\group\helper as group_helper;
use phpbb\pagination;
use phpbb\profilefields\manager as profilefields_manager;
use phpbb\request\request_interface;
use phpbb\template\template;
use phpbb\user;
use phpbbseo\framework\Context\EntitySeoContext;
use Symfony\Component\HttpFoundation\Response;

/**
 * Serves member profile (/member/{slug}-{id}/) and group (/group/{slug}-{id}/) SEO URLs
 * natively through phpBB's Symfony front controller (app.php) with full ACL & event parity.
 */
class MemberController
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
		private readonly group_helper $groupHelper,
		private readonly profilefields_manager $profileFieldsManager,
		private readonly EntitySeoContext $entityContext,
		private readonly SeoControllerHelper $seoHelper,
		private readonly string $rootPath,
		private readonly string $adminPath,
		private readonly string $phpExt
	) {
	}

	public function profile(int $id): Response
	{
		$this->seoHelper->includeDisplayFunctions();
		$this->seoHelper->includeUserFunctions();
		$this->seoHelper->includeModuleFunctions();

		$this->user->add_lang(['memberlist', 'groups']);
		$this->template->assign_var('S_IN_MEMBERLIST', true);

		$userId = $id;
		$this->request->overwrite('mode', 'viewprofile', request_interface::GET);
		$this->request->overwrite('u', $userId, request_interface::GET);
		$this->request->overwrite('mode', 'viewprofile', request_interface::REQUEST);
		$this->request->overwrite('u', $userId, request_interface::REQUEST);

		// Auth check BEFORE loading profile or redirecting
		if (!$this->auth->acl_gets('u_viewprofile', 'a_user', 'a_useradd', 'a_userdel')) {
			if ((int) $this->user->data['user_id'] !== ANONYMOUS) {
				send_status_line(403, 'Forbidden');
				trigger_error('NO_VIEW_USERS');
			}
			login_box('', $this->user->lang['LOGIN_EXPLAIN_VIEWPROFILE'] ?? $this->user->lang['LOGIN_EXPLAIN_MEMBERLIST']);
		}

		if ($userId === ANONYMOUS) {
			trigger_error('NO_USER');
		}

		$username = '';
		$sqlArray = [
			'SELECT' => 'u.*',
			'FROM'   => [USERS_TABLE => 'u'],
			'WHERE'  => 'u.user_id = ' . (int) $userId,
		];

		$user_id = $userId;
		$sql_array = $sqlArray;
		$vars = ['user_id', 'username', 'sql_array'];
		extract($this->seoHelper->dispatchCoreEvent($this->dispatcher, 'core.memberlist_modify_viewprofile_sql', compact($vars)));
		$sqlArray = $sql_array;

		$result = $this->db->sql_query($this->db->sql_build_query('SELECT', $sqlArray));
		$member = $this->db->sql_fetchrow($result);
		$this->db->sql_freeresult($result);

		if (!$member) {
			trigger_error('NO_USER');
		}

		if (!$this->auth->acl_get('a_user') && (int) $this->user->data['user_type'] !== USER_FOUNDER) {
			if ((int) $member['user_type'] === USER_IGNORE) {
				trigger_error('NO_USER');
			} elseif ((int) $member['user_type'] === USER_INACTIVE && (int) $member['user_inactive_reason'] !== INACTIVE_PROFILE) {
				trigger_error('NO_USER');
			}
		}

		$userId = (int) $member['user_id'];
		$this->entityContext->setMembers([$userId => (string) $member['username']]);

		if ($redirect = $this->seoHelper->checkCanonicalRedirect()) {
			return $redirect;
		}

		$authHiddenGroups = ($userId === (int) $this->user->data['user_id'] || $this->auth->acl_gets('a_group', 'a_groupadd', 'a_groupdel'));
		$sqlUidAry = $authHiddenGroups ? [$userId] : [$userId, (int) $this->user->data['user_id']];

		$sql_ary = [
			'SELECT'    => 'g.group_id, g.group_name, g.group_type, ug.user_id',
			'FROM'      => [GROUPS_TABLE => 'g'],
			'LEFT_JOIN' => [[
				'FROM' => [USER_GROUP_TABLE => 'ug'],
				'ON'   => 'g.group_id = ug.group_id',
			]],
			'WHERE'     => $this->db->sql_in_set('ug.user_id', $sqlUidAry) . ' AND ug.user_pending = 0',
		];

		$vars = ['sql_ary'];
		extract($this->seoHelper->dispatchCoreEvent($this->dispatcher, 'core.modify_memberlist_viewprofile_group_sql', compact($vars)));

		$result = $this->db->sql_query($this->db->sql_build_query('SELECT', $sql_ary));
		$profileGroups = $userGroups = [];
		while ($row = $this->db->sql_fetchrow($result)) {
			$row['user_id'] = (int) $row['user_id'];
			$row['group_id'] = (int) $row['group_id'];
			if ($row['user_id'] === $userId) {
				$profileGroups[] = $row;
			} else {
				$userGroups[$row['group_id']] = $row['group_id'];
			}
		}
		$this->db->sql_freeresult($result);

		$group_data = $group_sort = [];
		foreach ($profileGroups as $row) {
			if (!$authHiddenGroups && (int) $row['group_type'] === GROUP_HIDDEN && !isset($userGroups[$row['group_id']])) {
				continue;
			}
			$row['group_name'] = $this->groupHelper->get_name($row['group_name']);
			$group_sort[$row['group_id']] = utf8_clean_string($row['group_name']);
			$group_data[$row['group_id']] = $row;
		}
		asort($group_sort);

		$vars = ['group_data', 'group_sort'];
		extract($this->seoHelper->dispatchCoreEvent($this->dispatcher, 'core.modify_memberlist_viewprofile_group_data', compact($vars)));

		$groupOptions = '';
		foreach ($group_sort as $gid => $null) {
			$row = $group_data[$gid];
			$groupOptions .= '<option value="' . $row['group_id'] . '"' . (($row['group_id'] == $member['group_id']) ? ' selected="selected"' : '') . '>' . $row['group_name'] . '</option>';
		}

		$sql = 'SELECT friend, foe FROM ' . ZEBRA_TABLE . '
			WHERE zebra_id = ' . (int) $userId . ' AND user_id = ' . (int) $this->user->data['user_id'];
		$result = $this->db->sql_query($sql);
		$row = $this->db->sql_fetchrow($result);
		$this->db->sql_freeresult($result);
		$foe = $row ? (bool) $row['foe'] : false;
		$friend = $row ? (bool) $row['friend'] : false;

		if (!empty($this->config['load_onlinetrack'])) {
			$sql = 'SELECT MAX(session_time) AS session_time, MIN(session_viewonline) AS session_viewonline
				FROM ' . SESSIONS_TABLE . ' WHERE session_user_id = ' . (int) $userId;
			$result = $this->db->sql_query($sql);
			$sRow = $this->db->sql_fetchrow($result);
			$this->db->sql_freeresult($result);
			$member['session_time'] = $sRow['session_time'] ?? 0;
			$member['session_viewonline'] = $sRow['session_viewonline'] ?? 0;
		}

		if (!empty($this->config['load_user_activity'])) {
			display_user_activity($member);
		}

		$memberdays = max(1, round((time() - $member['user_regdate']) / 86400));
		$postsPerDay = $member['user_posts'] / $memberdays;
		$percentage = ($this->config['num_posts']) ? min(100, ($member['user_posts'] / $this->config['num_posts']) * 100) : 0;

		if (!empty($member['user_sig'])) {
			$parseFlags = ($member['user_sig_bbcode_bitfield'] ? OPTION_FLAG_BBCODE : 0) | OPTION_FLAG_SMILIES;
			$member['user_sig'] = generate_text_for_display($member['user_sig'], $member['user_sig_bbcode_uid'], $member['user_sig_bbcode_bitfield'], $parseFlags, true);
		}

		$zebra_enabled = $friends_enabled = $foes_enabled = $user_notes_enabled = $warn_user_enabled = false;
		if ($this->user->data['is_registered']) {
			$module = new \p_master();
			$module->list_modules('ucp');
			$module->list_modules('mcp');
			$user_notes_enabled = (bool) $module->loaded('mcp_notes', 'user_notes');
			$warn_user_enabled = (bool) $module->loaded('mcp_warn', 'warn_user');
			$zebra_enabled = (bool) $module->loaded('ucp_zebra');
			$friends_enabled = (bool) $module->loaded('ucp_zebra', 'friends');
			$foes_enabled = (bool) $module->loaded('ucp_zebra', 'foes');
			unset($module);
		}

		$profile_fields = [];
		if (!empty($this->config['load_cpf_viewprofile'])) {
			$pfData = $this->profileFieldsManager->grab_profile_fields_data($userId);
			$profile_fields = isset($pfData[$userId])
				? $this->profileFieldsManager->generate_profile_fields_template_data($pfData[$userId])
				: [];
		}

		$vars = ['member', 'user_notes_enabled', 'warn_user_enabled', 'zebra_enabled', 'friends_enabled', 'foes_enabled', 'friend', 'foe', 'profile_fields'];
		extract($this->seoHelper->dispatchCoreEvent($this->dispatcher, 'core.memberlist_view_profile', compact($vars)));

		$this->template->assign_vars(phpbb_show_profile($member, $user_notes_enabled, $warn_user_enabled));

		if ($this->auth->acl_getf_global('m_approve') || $this->auth->acl_get('a_user')) {
			$sql = 'SELECT COUNT(post_id) as posts_in_queue FROM ' . POSTS_TABLE . '
				WHERE poster_id = ' . (int) $userId . ' AND ' . $this->db->sql_in_set('post_visibility', [ITEM_UNAPPROVED, ITEM_REAPPROVE]);
			$result = $this->db->sql_query($sql);
			$member['posts_in_queue'] = (int) $this->db->sql_fetchfield('posts_in_queue');
			$this->db->sql_freeresult($result);
		} else {
			$member['posts_in_queue'] = 0;
		}

		$user_id = $userId;
		$template_ary = [
			'L_POSTS_IN_QUEUE'       => $this->user->lang('NUM_POSTS_IN_QUEUE', $member['posts_in_queue']),
			'POSTS_DAY'              => $this->user->lang('POST_DAY', $postsPerDay),
			'POSTS_PCT'              => $this->user->lang('POST_PCT', $percentage),
			'SIGNATURE'              => $member['user_sig'],
			'POSTS_IN_QUEUE'         => $member['posts_in_queue'],
			'PM_IMG'                 => $this->user->img('icon_contact_pm', $this->user->lang['SEND_PRIVATE_MESSAGE']),
			'L_SEND_EMAIL_USER'      => $this->user->lang('SEND_EMAIL_USER', $member['username']),
			'EMAIL_IMG'              => $this->user->img('icon_contact_email', $this->user->lang['EMAIL']),
			'JABBER_IMG'             => $this->user->img('icon_contact_jabber', $this->user->lang['JABBER']),
			'SEARCH_IMG'             => $this->user->img('icon_user_search', $this->user->lang['SEARCH']),
			'S_PROFILE_ACTION'       => append_sid("{$this->rootPath}memberlist.{$this->phpExt}", 'mode=group'),
			'S_GROUP_OPTIONS'        => $groupOptions,
			'S_CUSTOM_FIELDS'        => !empty($profile_fields['row']),
			'U_USER_ADMIN'           => $this->auth->acl_get('a_user') ? append_sid("{$this->adminPath}index.{$this->phpExt}", 'i=users&amp;mode=overview&amp;u=' . $userId, true, $this->user->session_id) : '',
			'U_USER_BAN'             => ($this->auth->acl_get('m_ban') && $userId != $this->user->data['user_id']) ? append_sid("{$this->rootPath}mcp.{$this->phpExt}", 'i=ban&amp;mode=user&amp;u=' . $userId, true, $this->user->session_id) : '',
			'U_MCP_QUEUE'            => $this->auth->acl_getf_global('m_approve') ? append_sid("{$this->rootPath}mcp.{$this->phpExt}", 'i=queue', true, $this->user->session_id) : '',
			'U_SWITCH_PERMISSIONS'   => ($this->auth->acl_get('a_switchperm') && $this->user->data['user_id'] != $userId) ? append_sid("{$this->rootPath}ucp.{$this->phpExt}", "mode=switch_perm&amp;u={$userId}&amp;hash=" . generate_link_hash('switchperm')) : '',
			'U_EDIT_SELF'            => ($userId == $this->user->data['user_id'] && $this->auth->acl_get('u_chgprofileinfo')) ? append_sid("{$this->rootPath}ucp.{$this->phpExt}", 'i=ucp_profile&amp;mode=profile_info') : '',
			'S_USER_NOTES'           => $user_notes_enabled,
			'S_WARN_USER'            => $warn_user_enabled,
			'S_ZEBRA'                => ($this->user->data['user_id'] != $userId && $this->user->data['is_registered'] && $zebra_enabled),
			'U_ADD_FRIEND'           => (!$friend && !$foe && $friends_enabled) ? append_sid("{$this->rootPath}ucp.{$this->phpExt}", 'i=zebra&amp;add=' . urlencode(html_entity_decode($member['username'], ENT_COMPAT))) : '',
			'U_ADD_FOE'              => (!$friend && !$foe && $foes_enabled) ? append_sid("{$this->rootPath}ucp.{$this->phpExt}", 'i=zebra&amp;mode=foes&amp;add=' . urlencode(html_entity_decode($member['username'], ENT_COMPAT))) : '',
			'U_REMOVE_FRIEND'        => ($friend && $friends_enabled) ? append_sid("{$this->rootPath}ucp.{$this->phpExt}", 'i=zebra&amp;remove=1&amp;usernames[]=' . $userId) : '',
			'U_REMOVE_FOE'           => ($foe && $foes_enabled) ? append_sid("{$this->rootPath}ucp.{$this->phpExt}", 'i=zebra&amp;remove=1&amp;mode=foes&amp;usernames[]=' . $userId) : '',
			'U_CANONICAL'            => generate_board_url() . '/' . append_sid("memberlist.{$this->phpExt}", 'mode=viewprofile&amp;u=' . $userId, true, ''),
		];

		$vars = ['template_ary', 'user_id', 'user_notes_enabled', 'warn_user_enabled', 'friend', 'friends_enabled', 'foe', 'foes_enabled'];
		extract($this->seoHelper->dispatchCoreEvent($this->dispatcher, 'core.memberlist_modify_view_profile_template_vars', compact($vars)));
		$this->template->assign_vars($template_ary);

		if (!empty($profile_fields['row'])) {
			$this->template->assign_vars($profile_fields['row']);
		}
		if (!empty($profile_fields['blockrow'])) {
			foreach ($profile_fields['blockrow'] as $fieldData) {
				$this->template->assign_block_vars('custom_fields', $fieldData);
			}
		}

		if ((int) $member['user_type'] === USER_INACTIVE) {
			$this->user->add_lang('acp/common');
			$reasons = [
				INACTIVE_REGISTER => $this->user->lang['INACTIVE_REASON_REGISTER'],
				INACTIVE_PROFILE  => $this->user->lang['INACTIVE_REASON_PROFILE'],
				INACTIVE_MANUAL   => $this->user->lang['INACTIVE_REASON_MANUAL'],
				INACTIVE_REMIND   => $this->user->lang['INACTIVE_REASON_REMIND'],
			];
			$this->template->assign_vars([
				'S_USER_INACTIVE'      => true,
				'USER_INACTIVE_REASON' => $reasons[$member['user_inactive_reason']] ?? $this->user->lang['INACTIVE_REASON_UNKNOWN'],
			]);
		}

		$pageTitle = sprintf($this->user->lang['VIEWING_PROFILE'], $member['username']);
		$this->template->assign_block_vars('navlinks', [
			'BREADCRUMB_NAME' => $this->user->lang('MEMBERLIST'),
			'U_BREADCRUMB'    => append_sid("{$this->rootPath}memberlist.{$this->phpExt}"),
		]);
		$this->template->assign_block_vars('navlinks', [
			'BREADCRUMB_NAME' => $member['username'],
			'U_BREADCRUMB'    => append_sid("{$this->rootPath}memberlist.{$this->phpExt}", "mode=viewprofile&u=$userId"),
		]);

		make_jumpbox(append_sid("{$this->rootPath}viewforum.{$this->phpExt}"));
		return $this->helper->render('memberlist_view.html', $pageTitle);
	}

	public function group(int $id): Response
	{
		$this->seoHelper->includeDisplayFunctions();
		$this->seoHelper->includeUserFunctions();
		$this->seoHelper->includeModuleFunctions();

		$this->user->add_lang(['memberlist', 'groups']);
		$this->template->assign_var('S_IN_MEMBERLIST', true);

		$groupId = $id;
		$this->request->overwrite('mode', 'group', request_interface::GET);
		$this->request->overwrite('g', $groupId, request_interface::GET);
		$this->request->overwrite('mode', 'group', request_interface::REQUEST);
		$this->request->overwrite('g', $groupId, request_interface::REQUEST);

		if (!$this->auth->acl_gets('u_viewprofile', 'a_user', 'a_useradd', 'a_userdel')) {
			if ((int) $this->user->data['user_id'] !== ANONYMOUS) {
				send_status_line(403, 'Forbidden');
				trigger_error('NO_VIEW_USERS');
			}
			login_box('', $this->user->lang['LOGIN_EXPLAIN_MEMBERLIST']);
		}

		$sql = 'SELECT g.*, ug.user_id, ug.group_leader
			FROM ' . GROUPS_TABLE . ' g
			LEFT JOIN ' . USER_GROUP_TABLE . ' ug ON (ug.user_pending = 0 AND ug.user_id = ' . (int) $this->user->data['user_id'] . ' AND ug.group_id = ' . (int) $groupId . ')
			WHERE g.group_id = ' . (int) $groupId;
		$result = $this->db->sql_query($sql);
		$groupRow = $this->db->sql_fetchrow($result);
		$this->db->sql_freeresult($result);

		if (!$groupRow) {
			trigger_error('NO_GROUP');
		}

		$typeMap = [
			GROUP_OPEN    => 'OPEN',
			GROUP_CLOSED  => 'CLOSED',
			GROUP_HIDDEN  => 'HIDDEN',
			GROUP_SPECIAL => 'SPECIAL',
			GROUP_FREE    => 'FREE',
		];
		$groupRow['l_group_type'] = $typeMap[$groupRow['group_type']] ?? 'OPEN';

		if ((int) $groupRow['group_type'] === GROUP_HIDDEN) {
			if (!$this->auth->acl_gets('a_group', 'a_groupadd', 'a_groupdel') && (int) $groupRow['user_id'] !== (int) $this->user->data['user_id']) {
				trigger_error('NO_GROUP');
			}
		}

		$this->entityContext->setGroups([$groupId => (string) $groupRow['group_name']]);

		if ($redirect = $this->seoHelper->checkCanonicalRedirect()) {
			return $redirect;
		}

		$start = max(0, $this->request->variable('start', 0));
		$defaultKey = 'c';
		$sortKey = $this->request->variable('sk', $defaultKey);
		$sortDir = $this->request->variable('sd', 'a');

		$sortKeyText = [
			'a' => $this->user->lang['SORT_USERNAME'],
			'c' => $this->user->lang['SORT_JOINED'],
			'd' => $this->user->lang['SORT_POST_COUNT'],
			'm' => $this->user->lang['SORT_RANK'],
		];
		if ($this->auth->acl_get('u_viewonline')) {
			$sortKeyText['l'] = $this->user->lang['SORT_LAST_ACTIVE'];
		}
		if ($this->auth->acl_get('a_user')) {
			$sortKeyText['e'] = $this->user->lang['SORT_EMAIL'];
		}

		$sortKeySql = [
			'a' => 'u.username_clean',
			'c' => 'u.user_regdate',
			'd' => 'u.user_posts',
			'l' => 'u.user_lastvisit',
			'm' => 'u.user_rank',
			'e' => 'u.user_email',
		];
		if (!isset($sortKeySql[$sortKey])) {
			$sortKey = $defaultKey;
		}

		$sSortKey = '';
		foreach ($sortKeyText as $key => $value) {
			$sSortKey .= '<option value="' . $key . '"' . (($sortKey === $key) ? ' selected="selected"' : '') . '>' . $value . '</option>';
		}
		$sSortDir = '';
		foreach (['a' => $this->user->lang['ASCENDING'], 'd' => $this->user->lang['DESCENDING']] as $key => $value) {
			$sSortDir .= '<option value="' . $key . '"' . (($sortDir === $key) ? ' selected="selected"' : '') . '>' . $value . '</option>';
		}

		$userTypes = [USER_NORMAL, USER_FOUNDER];
		if ($this->auth->acl_get('a_user')) {
			$userTypes[] = USER_INACTIVE;
		}

		$avatarImg = phpbb_get_group_avatar($groupRow);
		$groupRankData = ['title' => null, 'img' => null, 'img_src' => null];
		if ($groupRow['group_rank']) {
			$groupRankData = $this->groupHelper->get_rank($groupRow);
			if ($groupRankData['img']) {
				$groupRankData['img'] .= '<br />';
			}
		}

		$canManageGroup = false;
		if ($this->user->data['is_registered'] && $groupRow['group_leader']) {
			$module = new \p_master();
			$module->list_modules('ucp');
			$canManageGroup = (bool) $module->is_active('ucp_groups', 'manage');
			unset($module);
		}

		$groupName = $this->groupHelper->get_name($groupRow['group_name']);
		$this->template->assign_block_vars('navlinks', [
			'BREADCRUMB_NAME' => $groupName,
			'U_BREADCRUMB'    => append_sid("{$this->rootPath}memberlist.{$this->phpExt}", "mode=group&amp;g=$groupId"),
		]);

		$this->template->assign_vars([
			'GROUP_DESC'  => generate_text_for_display($groupRow['group_desc'], $groupRow['group_desc_uid'], $groupRow['group_desc_bitfield'], $groupRow['group_desc_options']),
			'GROUP_NAME'  => $groupName,
			'GROUP_COLOR' => $groupRow['group_colour'],
			'GROUP_TYPE'  => $this->user->lang['GROUP_IS_' . $groupRow['l_group_type']],
			'GROUP_RANK'  => $groupRankData['title'],
			'AVATAR_IMG'  => $avatarImg,
			'RANK_IMG'    => $groupRankData['img'],
			'RANK_IMG_SRC'=> $groupRankData['img_src'],
			'U_PM'        => ($this->auth->acl_get('u_sendpm') && $this->auth->acl_get('u_masspm_group') && $groupRow['group_receive_pm'] && $this->config['allow_privmsg'] && $this->config['allow_mass_pm']) ? append_sid("{$this->rootPath}ucp.{$this->phpExt}", 'i=pm&amp;mode=compose&amp;g=' . $groupId) : '',
			'U_MANAGE'    => $canManageGroup ? append_sid("{$this->rootPath}ucp.{$this->phpExt}", 'i=ucp_groups&amp;mode=manage') : false,
		]);

		$firstChar = $this->request->variable('first_char', '');
		$sqlWhere = " AND ug.user_pending = 0 AND u.user_id = ug.user_id AND ug.group_id = $groupId";
		if ($firstChar === 'other') {
			for ($i = 97; $i < 123; $i++) {
				$sqlWhere .= ' AND u.username_clean NOT ' . $this->db->sql_like_expression(chr($i) . $this->db->get_any_char());
			}
		} elseif ($firstChar !== '') {
			$sqlWhere .= ' AND u.username_clean ' . $this->db->sql_like_expression(substr($firstChar, 0, 1) . $this->db->get_any_char());
		}

		$orderBy = 'ug.group_leader DESC, ' . $sortKeySql[$sortKey] . ' ' . (($sortDir === 'a') ? 'ASC' : 'DESC');
		if ($sortKey === 'm' || $sortKey === 'd') {
			$orderBy .= ', u.user_id ASC';
		}

		$sql_select = ', ug.group_leader';
		$sql_from = ', ' . USER_GROUP_TABLE . ' ug ';
		$sql_where = $sqlWhere;
		$sql_where_data = " AND u.user_id = ug.user_id AND ug.group_id = $groupId";
		$sort_key = $sortKey;
		$sort_dir = $sortDir;
		$sort_key_sql = $sortKeySql;
		$order_by = $orderBy;
		$vars = ['order_by', 'sort_dir', 'sort_key', 'sort_key_sql', 'sql_from', 'sql_select', 'sql_where', 'sql_where_data'];
		extract($this->seoHelper->dispatchCoreEvent($this->dispatcher, 'core.memberlist_modify_sql_query_data', compact($vars)));

		$sql = 'SELECT COUNT(u.user_id) AS total_users FROM ' . USERS_TABLE . " u$sql_from
			WHERE " . $this->db->sql_in_set('u.user_type', $userTypes) . " $sql_where";
		$result = $this->db->sql_query($sql);
		$total_users = (int) $this->db->sql_fetchfield('total_users');
		$this->db->sql_freeresult($result);

		$perPage = (int) ($this->config['topics_per_page'] ?? 50);
		$start = $this->pagination->validate_start($start, $perPage, $total_users);

		$sql = 'SELECT u.user_id FROM ' . USERS_TABLE . " u$sql_from
			WHERE " . $this->db->sql_in_set('u.user_type', $userTypes) . " $sql_where ORDER BY $order_by";
		$result = $this->db->sql_query_limit($sql, $perPage, $start);
		$user_list = [];
		while ($row = $this->db->sql_fetchrow($result)) {
			$user_list[] = (int) $row['user_id'];
		}
		$this->db->sql_freeresult($result);

		$params = ["g=$groupId", "mode=group"];
		$sort_params = ["g=$groupId", "mode=group"];
		$uFirstCharParams = "g=$groupId&amp;";
		if ($firstChar !== '') {
			$params[] = 'first_char=' . urlencode($firstChar);
			$sort_params[] = 'first_char=' . urlencode($firstChar);
		}
		if ($sortKey !== $defaultKey) {
			$params[] = 'sk=' . urlencode($sortKey);
		}
		if ($sortDir !== 'a') {
			$params[] = 'sd=' . urlencode($sortDir);
		}

		$first_characters = ['' => $this->user->lang['ALL']];
		for ($i = 97; $i < 123; $i++) {
			$first_characters[chr($i)] = chr($i - 32);
		}
		$first_characters['other'] = $this->user->lang['OTHER'];
		$first_char_block_vars = [];
		foreach ($first_characters as $char => $desc) {
			$first_char_block_vars[] = [
				'DESC'       => $desc,
				'VALUE'      => $char,
				'S_SELECTED' => ($firstChar === $char),
				'U_SORT'     => append_sid("{$this->rootPath}memberlist.{$this->phpExt}", $uFirstCharParams . 'first_char=' . $char) . '#memberlist',
			];
		}

		$u_first_char_params = $uFirstCharParams;
		$vars = ['sort_params', 'params', 'first_characters', 'u_first_char_params', 'first_char_block_vars', 'total_users'];
		extract($this->seoHelper->dispatchCoreEvent($this->dispatcher, 'core.memberlist_modify_sort_pagination_params', compact($vars)));
		$this->template->assign_block_vars_array('first_char', $first_char_block_vars);

		$paginationUrl = append_sid("{$this->rootPath}memberlist.{$this->phpExt}", implode('&amp;', $params));
		$sortUrl = append_sid("{$this->rootPath}memberlist.{$this->phpExt}", implode('&amp;', $sort_params));

		if (!empty($this->config['load_cpf_memberlist'])) {
			foreach ($this->profileFieldsManager->generate_profile_fields_template_headlines('field_show_on_ml') as $pf) {
				$this->template->assign_block_vars('custom_fields', $pf);
			}
		}

		$leadersSet = false;
		if (!empty($user_list)) {
			$sql = 'SELECT session_user_id, MAX(session_time) AS session_time, MIN(session_viewonline) AS session_viewonline
				FROM ' . SESSIONS_TABLE . ' WHERE session_time >= ' . (time() - $this->config['session_length']) . '
				AND ' . $this->db->sql_in_set('session_user_id', $user_list) . ' GROUP BY session_user_id';
			$result = $this->db->sql_query($sql);
			$sessionAry = [];
			while ($row = $this->db->sql_fetchrow($result)) {
				$sessionAry[$row['session_user_id']] = [
					'session_time'       => $row['session_time'],
					'session_viewonline' => $row['session_viewonline'],
				];
			}
			$this->db->sql_freeresult($result);

			$mode = 'group';
			$sql_array = [
				'SELECT' => 'u.*' . $sql_select,
				'FROM'   => [USERS_TABLE => 'u', USER_GROUP_TABLE => 'ug'],
				'WHERE'  => $this->db->sql_in_set('u.user_id', $user_list) . $sql_where_data,
			];
			$vars = ['mode', 'sql_select', 'sql_from', 'sql_array', 'user_list'];
			extract($this->seoHelper->dispatchCoreEvent($this->dispatcher, 'core.memberlist_modify_memberrow_sql', compact($vars)));

			$result = $this->db->sql_query($this->db->sql_build_query('SELECT', $sql_array));
			$idCache = [];
			while ($row = $this->db->sql_fetchrow($result)) {
				$row['session_time'] = $sessionAry[$row['user_id']]['session_time'] ?? 0;
				$row['session_viewonline'] = $sessionAry[$row['user_id']]['session_viewonline'] ?? 0;
				$row['last_visit'] = $row['user_last_active'] ?: $row['session_time'];
				$idCache[$row['user_id']] = $row;
			}
			$this->db->sql_freeresult($result);

			$profileFieldsCache = [];
			if (!empty($this->config['load_cpf_memberlist'])) {
				$profileFieldsCache = $this->profileFieldsManager->grab_profile_fields_data($user_list);
				foreach ($profileFieldsCache as $uid => $fields) {
					foreach ($fields as $ident => $field) {
						if (empty($field['data']['field_show_on_ml'])) {
							unset($profileFieldsCache[$uid][$ident]);
						}
					}
				}
			}

			if ($sortKey === 'l') {
				usort($user_list, 'phpbb_sort_last_active');
			}

			$use_contact_fields = true;
			$vars = ['user_list', 'use_contact_fields'];
			extract($this->seoHelper->dispatchCoreEvent($this->dispatcher, 'core.memberlist_memberrow_before', compact($vars)));

			foreach ($user_list as $i => $uid) {
				if (!isset($idCache[$uid])) {
					continue;
				}
				$row = $idCache[$uid];
				$isLeader = !empty($row['group_leader']);
				$leadersSet = $leadersSet || $isLeader;

				$cpRow = [];
				if (!empty($this->config['load_cpf_memberlist']) && isset($profileFieldsCache[$uid])) {
					$cpRow = $this->profileFieldsManager->generate_profile_fields_template_data($profileFieldsCache[$uid], $use_contact_fields);
				}

				$memberrow = array_merge(phpbb_show_profile($row, false, false, false), [
					'ROW_NUMBER'       => $i + ($start + 1),
					'S_CUSTOM_PROFILE' => !empty($cpRow['row']),
					'S_GROUP_LEADER'   => $isLeader,
					'S_INACTIVE'       => ((int) $row['user_type'] === USER_INACTIVE),
					'U_VIEW_PROFILE'   => get_username_string('profile', $uid, $row['username']),
				]);
				if (!empty($cpRow['row'])) {
					$memberrow = array_merge($memberrow, $cpRow['row']);
				}

				$user_id = $uid;
				$vars = ['user_id', 'row', 'memberrow'];
				extract($this->seoHelper->dispatchCoreEvent($this->dispatcher, 'core.memberlist_modify_memberrow', compact($vars)));

				$this->template->assign_block_vars('memberrow', $memberrow);
				if (!empty($cpRow['blockrow'])) {
					foreach ($cpRow['blockrow'] as $fieldData) {
						$this->template->assign_block_vars('memberrow.custom_fields', $fieldData);
					}
				}
			}
		}

		$this->pagination->generate_template_pagination($paginationUrl, 'pagination', 'start', $total_users, $perPage, $start);

		$sort_url = $sortUrl;
		$sortSep = str_contains($sortUrl, '?') ? '&amp;' : '?';
		$template_vars = [
			'TOTAL_USERS'         => $this->user->lang('LIST_USERS', (int) $total_users),
			'PROFILE_IMG'         => $this->user->img('icon_user_profile', $this->user->lang['PROFILE']),
			'PM_IMG'              => $this->user->img('icon_contact_pm', $this->user->lang['SEND_PRIVATE_MESSAGE']),
			'EMAIL_IMG'           => $this->user->img('icon_contact_email', $this->user->lang['EMAIL']),
			'JABBER_IMG'          => $this->user->img('icon_contact_jabber', $this->user->lang['JABBER']),
			'SEARCH_IMG'          => $this->user->img('icon_user_search', $this->user->lang['SEARCH']),
			'U_FIND_MEMBER'       => ($this->config['load_search'] || $this->auth->acl_get('a_')) ? append_sid("{$this->rootPath}memberlist.{$this->phpExt}", 'mode=searchuser') : '',
			'U_HIDE_FIND_MEMBER'  => '',
			'U_LIVE_SEARCH'       => $this->config['allow_live_searches'] ? append_sid("{$this->rootPath}memberlist.{$this->phpExt}", 'mode=livesearch') : false,
			'U_SORT_USERNAME'     => $sortUrl . $sortSep . 'sk=a&amp;sd=' . (($sortKey === 'a' && $sortDir === 'a') ? 'd' : 'a'),
			'U_SORT_JOINED'       => $sortUrl . $sortSep . 'sk=c&amp;sd=' . (($sortKey === 'c' && $sortDir === 'd') ? 'a' : 'd'),
			'U_SORT_POSTS'        => $sortUrl . $sortSep . 'sk=d&amp;sd=' . (($sortKey === 'd' && $sortDir === 'd') ? 'a' : 'd'),
			'U_SORT_EMAIL'        => $sortUrl . $sortSep . 'sk=e&amp;sd=' . (($sortKey === 'e' && $sortDir === 'd') ? 'a' : 'd'),
			'U_SORT_ACTIVE'       => $this->auth->acl_get('u_viewonline') ? $sortUrl . $sortSep . 'sk=l&amp;sd=' . (($sortKey === 'l' && $sortDir === 'd') ? 'a' : 'd') : '',
			'U_SORT_RANK'         => $sortUrl . $sortSep . 'sk=m&amp;sd=' . (($sortKey === 'm' && $sortDir === 'd') ? 'a' : 'd'),
			'U_LIST_CHAR'         => $sortUrl . $sortSep . 'sk=a&amp;sd=' . (($sortKey === 'l' && $sortDir === 'd') ? 'a' : 'd'),
			'S_SHOW_GROUP'        => true,
			'S_VIEWONLINE'        => $this->auth->acl_get('u_viewonline'),
			'S_LEADERS_SET'       => $leadersSet,
			'S_MODE_SELECT'       => $sSortKey,
			'S_ORDER_SELECT'      => $sSortDir,
			'S_MODE_ACTION'       => $paginationUrl,
		];
		$vars = ['params', 'sort_url', 'template_vars'];
		extract($this->seoHelper->dispatchCoreEvent($this->dispatcher, 'core.memberlist_modify_template_vars', compact($vars)));
		$this->template->assign_vars($template_vars);

		make_jumpbox(append_sid("{$this->rootPath}viewforum.{$this->phpExt}"));
		return $this->helper->render('memberlist_body.html', $groupName);
	}
}
