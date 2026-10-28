<?php
declare(strict_types=1);

namespace phpbbseo\framework\acp;

use phpbbseo\framework\Rewrite\RouteCacheCompiler;
use phpbbseo\framework\Rewrite\UrlPatternCompiler;
use phpbbseo\framework\Rewrite\PatternConflictDetector;
use phpbbseo\framework\Rewrite\PermalinkConfiguration;
use phpbbseo\framework\Configuration\ConfigurationProvider;
use phpbbseo\framework\Version\Version;
use phpbbseo\framework\Update\UpdateChecker;
use phpbbseo\framework\Update\UpdateResult;

/**
 * ACP Controller for phpBB SEO Framework (Dashboard & Permalinks).
 */
class main_module
{
    public string $u_action = '';
    public string $tpl_name = '';
    public string $page_title = '';

    public function main(string $id, string $mode): void
    {
        global $phpbb_container, $user, $template, $request, $config;

        $user->add_lang_ext('phpbbseo/framework', ['acp_seo', 'info_acp_main']);

        /** @var ConfigurationProvider $configProvider */
        $configProvider = $phpbb_container->get('phpbbseo.framework.configuration.provider');

        // Extract clean board base URL for real-time preview computation
        $boardUrl = generate_board_url();

        // Base clean URL for sidebar navigation links across modules
        $baseAction = $this->u_action;
        $cleanAction = preg_replace('/&amp;mode=[a-z0-9_]+/i', '', $baseAction);
        $cleanAction = preg_replace('/&mode=[a-z0-9_]+/i', '', $cleanAction);
        $cleanActionNoModule = preg_replace('/&amp;i=[^&]+/i', '', $cleanAction);
        $cleanActionNoModule = preg_replace('/&i=[^&]+/i', '', $cleanActionNoModule);

        /** @var \phpbb\extension\manager $extManager */
        $extManager = $phpbb_container->get('ext.manager');
        $isProEnabled = $extManager->is_enabled('phpbbseo/pro');

        $template->assign_vars([
            'PSEO_ACTIVE_MODE'         => $mode,
            'PSEO_BASE_URL'            => $boardUrl,
            'PSEO_VERSION'             => Version::getVersion(),
            'PSEO_EDITION'             => $isProEnabled ? 'Pro' : 'Lite',
            'PSEO_ASSET_VERSION'       => Version::getVersion() . '.' . time(),
            'PSEO_FULL_VERSION'        => 'v' . Version::getVersion() . ' • ' . ($isProEnabled ? 'Pro' : 'Lite') . ' Edition',
            'U_ACTION_DASHBOARD'       => $cleanAction . '&amp;mode=dashboard',
            'U_ACTION_PERMALINKS'      => $cleanAction . '&amp;mode=permalinks',
            'U_ACTION_TITLES_META'     => $cleanAction . '&amp;mode=titles_meta',
            'U_ACTION_SITEMAP'         => $cleanAction . '&amp;mode=sitemap',
            'U_ACTION_SAFE_UNINSTALL'  => $cleanAction . '&amp;mode=safe_uninstall',
            'U_ACTION_PRO_OVERVIEW'    => $cleanActionNoModule . '&amp;i=\\phpbbseo\\pro\\acp\\pro_module&amp;mode=overview',
            'U_ACTION_PRO_ANALYZER'    => $cleanActionNoModule . '&amp;i=\\phpbbseo\\pro\\acp\\pro_module&amp;mode=analyzer',
            'U_ACTION_PRO_TITLES_META' => $cleanActionNoModule . '&amp;i=\\phpbbseo\\pro\\acp\\pro_module&amp;mode=titles_meta',
            'U_ACTION_PRO_SOCIAL'      => $cleanActionNoModule . '&amp;i=\\phpbbseo\\pro\\acp\\pro_module&amp;mode=social',
            'U_ACTION_PRO_SCHEMA'      => $cleanActionNoModule . '&amp;i=\\phpbbseo\\pro\\acp\\pro_module&amp;mode=schema',
            'U_ACTION_PRO_GSC'         => $cleanActionNoModule . '&amp;i=\\phpbbseo\\pro\\acp\\pro_module&amp;mode=gsc',
            'U_ACTION_PRO_MONITOR_404' => $cleanActionNoModule . '&amp;i=\\phpbbseo\\pro\\acp\\pro_module&amp;mode=monitor_404',
            'U_ACTION_PRO_REDIRECTS'   => $cleanActionNoModule . '&amp;i=\\phpbbseo\\pro\\acp\\pro_module&amp;mode=redirects',
            'U_ACTION_PRO_ROBOTS'      => $cleanActionNoModule . '&amp;i=\\phpbbseo\\pro\\acp\\pro_module&amp;mode=robots',
            'U_ACTION_PRO_INDEXNOW'    => $cleanActionNoModule . '&amp;i=\\phpbbseo\\pro\\acp\\pro_module&amp;mode=indexnow',
            'S_SEO_ENABLED'            => $configProvider->isEnabled(),
            'S_REWRITE_ENABLED'        => $configProvider->isRewriteEnabled(),
            'S_PRO_ENABLED'            => $isProEnabled,
        ]);

        switch ($mode) {
            case 'dashboard':
                $this->handleDashboard($phpbb_container, $user, $template, $request, $configProvider, $config);
                break;

            case 'permalinks':
                $this->handlePermalinks($phpbb_container, $user, $template, $request, $config);
                break;

            case 'titles_meta':
                $this->handleTitlesMeta($phpbb_container, $user, $template, $request, $config);
                break;

            case 'sitemap':
                $this->handleSitemap($phpbb_container, $user, $template, $request, $config);
                break;

            case 'safe_uninstall':
                $this->handleSafeUninstall($phpbb_container, $user, $template, $request, $config);
                break;

            default:
                trigger_error('NO_MODE', E_USER_ERROR);
        }
    }

    private function handleDashboard($container, $user, $template, $request, $configProvider, $config): void
    {
        $this->tpl_name = '@phpbbseo_framework/acp_seo_dashboard';
        $this->page_title = $user->lang('ACP_PHPBBSEO_DASHBOARD');

        add_form_key('acp_seo_dashboard');

        // 1. Process Master Switch Submission
        if ($request->is_set_post('submit_general')) {
            if (!check_form_key('acp_seo_dashboard')) {
                trigger_error($user->lang('FORM_INVALID') . adm_back_link($this->u_action . '&amp;mode=dashboard'), E_USER_WARNING);
            }

            $enableFramework = $request->variable('phpbbseo_framework_enable', 0) ? '1' : '0';
            $config->set('phpbbseo_framework_enable', $enableFramework);

            try {
                /** @var RouteCacheCompiler $routeCompiler */
                $routeCompiler = $container->get('phpbbseo.framework.rewrite.route_cache_compiler');
                /** @var PermalinkConfiguration $permalinkConfig */
                $permalinkConfig = $container->get('phpbbseo.framework.rewrite.permalink_configuration');
                $patterns = [
                    'forum'      => $permalinkConfig->getPattern('forum'),
                    'forum_page' => $permalinkConfig->getPattern('forum_page'),
                    'topic'      => $permalinkConfig->getPattern('topic'),
                    'topic_page' => $permalinkConfig->getPattern('topic_page'),
                    'member'     => $permalinkConfig->getPattern('member'),
                    'group'      => $permalinkConfig->getPattern('group'),
                ];
                $routeCompiler->compileAndDump($patterns);
            } catch (\Throwable $e) {
                // Non-fatal, routes recompile on demand
            }

            trigger_error($user->lang('SEO_DASHBOARD_SAVED') . adm_back_link($this->u_action . '&amp;mode=dashboard'));
        }

        // 2. Process Manual Route Recompile Action
        if ($request->is_set_post('action_recompile_cache')) {
            if (!check_form_key('acp_seo_dashboard')) {
                trigger_error($user->lang('FORM_INVALID') . adm_back_link($this->u_action . '&amp;mode=dashboard'), E_USER_WARNING);
            }

            try {
                /** @var RouteCacheCompiler $routeCompiler */
                $routeCompiler = $container->get('phpbbseo.framework.rewrite.route_cache_compiler');
                /** @var PermalinkConfiguration $permalinkConfig */
                $permalinkConfig = $container->get('phpbbseo.framework.rewrite.permalink_configuration');
                $patterns = [
                    'forum'      => $permalinkConfig->getPattern('forum'),
                    'forum_page' => $permalinkConfig->getPattern('forum_page'),
                    'topic'      => $permalinkConfig->getPattern('topic'),
                    'topic_page' => $permalinkConfig->getPattern('topic_page'),
                    'member'     => $permalinkConfig->getPattern('member'),
                    'group'      => $permalinkConfig->getPattern('group'),
                ];
                $routeCompiler->compileAndDump($patterns);
                trigger_error($user->lang('SEO_CACHE_REBUILT_SUCCESS') . adm_back_link($this->u_action . '&amp;mode=dashboard'));
            } catch (\Throwable $e) {
                trigger_error($e->getMessage() . adm_back_link($this->u_action . '&amp;mode=dashboard'), E_USER_WARNING);
            }
        }

        /** @var PermalinkConfiguration $permalinkConfig */
        $permalinkConfig = $container->get('phpbbseo.framework.rewrite.permalink_configuration');

        /** @var UpdateChecker $updateChecker */
        $updateChecker = $container->get('phpbbseo.framework.update.checker');

        $isManualCheck = (bool) $request->variable('check_updates', 0);
        $updateResult = $updateChecker->check($isManualCheck);

        // 3. Compute Database Slug Coverage Statistics
        $db = $container->get('dbal.conn');
        $tablePrefix = $container->getParameter('core.table_prefix');

        $slugCounts = [1 => 0, 2 => 0, 3 => 0, 4 => 0];
        try {
            $sql = 'SELECT resource_type, COUNT(resource_id) AS total_slugs
                    FROM ' . $tablePrefix . 'seo_slugs
                    GROUP BY resource_type';
            $res = $db->sql_query($sql);
            while ($row = $db->sql_fetchrow($res)) {
                $slugCounts[(int) $row['resource_type']] = (int) $row['total_slugs'];
            }
            $db->sql_freeresult($res);
        } catch (\Throwable $e) {
            // Table might not exist or error
        }

        // Fetch actual table entity counts (more accurate than desynced board stats)
        $totalTopics = 0;
        try {
            $sql = 'SELECT COUNT(topic_id) as total_topics FROM ' . TOPICS_TABLE;
            $res = $db->sql_query($sql);
            $totalTopics = (int) $db->sql_fetchfield('total_topics');
            $db->sql_freeresult($res);
        } catch (\Throwable $e) {
            $totalTopics = (int) ($config['num_topics'] ?? 0);
        }

        $totalForums = 0;
        try {
            $sql = 'SELECT COUNT(forum_id) as total_forums FROM ' . FORUMS_TABLE;
            $res = $db->sql_query($sql);
            $totalForums = (int) $db->sql_fetchfield('total_forums');
            $db->sql_freeresult($res);
        } catch (\Throwable $e) {
            $totalForums = max(1, $slugCounts[1]);
        }

        // Real users: exclude bots and anonymous guests (user_type = USER_IGNORE / 2)
        $userIgnoreConst = defined('USER_IGNORE') ? USER_IGNORE : 2;
        $totalUsers = 0;
        $memberSlugs = 0;
        try {
            $sql = 'SELECT COUNT(user_id) as total_users FROM ' . USERS_TABLE . ' WHERE user_type <> ' . (int) $userIgnoreConst;
            $res = $db->sql_query($sql);
            $totalUsers = (int) $db->sql_fetchfield('total_users');
            $db->sql_freeresult($res);

            $sql = 'SELECT COUNT(s.resource_id) as member_slugs
                    FROM ' . $tablePrefix . 'seo_slugs s
                    INNER JOIN ' . USERS_TABLE . ' u ON u.user_id = s.resource_id
                    WHERE s.resource_type = 3 AND u.user_type <> ' . (int) $userIgnoreConst;
            $res = $db->sql_query($sql);
            $memberSlugs = (int) $db->sql_fetchfield('member_slugs');
            $db->sql_freeresult($res);
        } catch (\Throwable $e) {
            $totalUsers = (int) ($config['num_users'] ?? 0);
            $memberSlugs = $slugCounts[3];
        }

        $topicCoverage = ($totalTopics > 0)
            ? min(100, (int) round(($slugCounts[2] / $totalTopics) * 100))
            : 100;
        $forumCoverage = ($totalForums > 0)
            ? min(100, (int) round(($slugCounts[1] / max(1, $totalForums)) * 100))
            : 100;
        $memberCoverage = ($totalUsers > 0)
            ? min(100, (int) round(($memberSlugs / max(1, $totalUsers)) * 100))
            : 100;

        $totalEntities = $totalTopics + $totalForums + $totalUsers;
        $totalCovered = $slugCounts[2] + $slugCounts[1] + $memberSlugs;
        $globalCoverage = ($totalEntities > 0)
            ? min(100, (int) round(($totalCovered / $totalEntities) * 100))
            : 100;

        // 4. Web Server Rewrite Rules Generation
        $scriptPath = (string) ($config['script_path'] ?? '/');
        $scriptPath = '/' . trim($scriptPath, '/');
        $subDir = ($scriptPath === '/') ? '' : $scriptPath;

        $rewriteApache = "<IfModule mod_rewrite.c>\n" .
            "RewriteEngine On\n" .
            "RewriteCond %{REQUEST_FILENAME} !-f\n" .
            "RewriteCond %{REQUEST_FILENAME} !-d\n" .
            "RewriteRule ^(.*)$ ext/phpbbseo/framework/rewrite.php [QSA,L]\n" .
            "</IfModule>";

        $rewriteNginxRoot = "location / {\n" .
            "\ttry_files \$uri \$uri/ /ext/phpbbseo/framework/rewrite.php?\$query_string;\n" .
            "}";

        $nginxSubPath = ($subDir !== '') ? $subDir : '/forum';
        $rewriteNginxSub = "location {$nginxSubPath}/ {\n" .
            "\ttry_files \$uri \$uri/ {$nginxSubPath}/ext/phpbbseo/framework/rewrite.php?\$query_string;\n" .
            "}";

        $sitemapEnabled = (string) ($config['seo_sitemap_enable'] ?? '1') === '1';
        $boardUrl = generate_board_url();
        $sitemapUrl = $boardUrl . '/sitemap.xml';

        $template->assign_vars([
            'S_SEO_FRAMEWORK_ENABLE'  => (bool) ($config['phpbbseo_framework_enable'] ?? true),
            'STAT_TOPIC_SLUGS'        => number_format($slugCounts[2]),
            'STAT_TOTAL_TOPICS'       => number_format($totalTopics),
            'STAT_TOPIC_COVERAGE'     => $topicCoverage,
            'STAT_FORUM_SLUGS'        => number_format($slugCounts[1]),
            'STAT_TOTAL_FORUMS'       => number_format($totalForums),
            'STAT_FORUM_COVERAGE'     => $forumCoverage,
            'STAT_MEMBER_SLUGS'       => number_format($memberSlugs),
            'STAT_TOTAL_USERS'        => number_format($totalUsers),
            'STAT_MEMBER_COVERAGE'    => $memberCoverage,
            'STAT_GLOBAL_COVERAGE'    => $globalCoverage,
            'S_SITEMAP_ENABLED'       => $sitemapEnabled,
            'SITEMAP_URL'             => $sitemapUrl,
            'BOARD_SUBDIR'            => $subDir !== '' ? $subDir : '/',
            'REWRITE_APACHE'          => $rewriteApache,
            'REWRITE_NGINX_ROOT'      => $rewriteNginxRoot,
            'REWRITE_NGINX_SUB'       => $rewriteNginxSub,
            'U_ACTION_DASHBOARD'      => $this->u_action . '&amp;mode=dashboard',
            'SEO_PRESET'              => $permalinkConfig->getActivePreset(),
            'PATTERN_FORUM'           => $permalinkConfig->getPattern('forum'),
            'PATTERN_TOPIC'           => $permalinkConfig->getPattern('topic'),
            'PATTERN_MEMBER'          => $permalinkConfig->getPattern('member'),
            'PATTERN_GROUP'           => $permalinkConfig->getPattern('group'),
            'PSEO_UPDATE_STATUS'      => $updateResult->getStatus(),
            'PSEO_UPDATE_AVAILABLE'   => $updateResult->isUpdateAvailable(),
            'PSEO_UPDATE_AHEAD'       => $updateResult->isAhead(),
            'PSEO_UPDATE_CURRENT'     => ($updateResult->getStatus() === UpdateResult::STATUS_UP_TO_DATE),
            'PSEO_UPDATE_UNAVAILABLE' => ($updateResult->getStatus() === UpdateResult::STATUS_UNAVAILABLE),
            'PSEO_LATEST_VERSION'     => $updateResult->getLatestVersion(),
            'PSEO_RELEASE_URL'        => $updateResult->getReleaseUrl(),
            'PSEO_DOWNLOAD_URL'       => $updateResult->getDownloadUrl(),
            'PSEO_CHECKED_AT'         => $updateResult->getCheckedAt() > 0 ? $user->format_date($updateResult->getCheckedAt()) : '',
            'U_CHECK_UPDATES'         => $this->u_action . '&amp;mode=dashboard&amp;check_updates=1',
            'S_MANUAL_CHECKED'        => $isManualCheck,
        ]);
    }

    private function handlePermalinks($container, $user, $template, $request, $config): void
    {
        $this->tpl_name = '@phpbbseo_framework/acp_seo_permalinks';
        $this->page_title = $user->lang('ACP_PHPBBSEO_PERMALINKS');

        /** @var PermalinkConfiguration $permalinkConfig */
        $permalinkConfig = $container->get('phpbbseo.framework.rewrite.permalink_configuration');
        /** @var UrlPatternCompiler $patternCompiler */
        $patternCompiler = $container->get('phpbbseo.framework.rewrite.url_pattern_compiler');
        /** @var RouteCacheCompiler $routeCompiler */
        $routeCompiler = $container->get('phpbbseo.framework.rewrite.route_cache_compiler');

        $errors = [];
        add_form_key('acp_seo_permalinks');

        // Form submission
        if ($request->is_set_post('submit')) {
            if (!check_form_key('acp_seo_permalinks')) {
                $errors[] = $user->lang('FORM_INVALID');
            } else {
                $patternForum  = trim($request->variable('pattern_forum', '', true));
                $patternTopic  = trim($request->variable('pattern_topic', '', true));
                $patternMember = trim($request->variable('pattern_member', '', true));
                $patternGroup  = trim($request->variable('pattern_group', '', true));

                // Normalization: Ensure leading slash
                $patternForum  = '/' . ltrim($patternForum, '/');
                $patternTopic  = '/' . ltrim($patternTopic, '/');
                $patternMember = '/' . ltrim($patternMember, '/');
                $patternGroup  = '/' . ltrim($patternGroup, '/');
                $legacyUsu          = $request->variable('legacy_usu_enabled', 0) ? 1 : 0;
                $migrationRedirect  = $request->variable('migration_redirect_enabled', 0) ? 1 : 0;
                $migrationPreserve  = $request->variable('migration_preserve_ids', 0) ? 1 : 0;
                $transliterateSlugs = $request->variable('transliterate_slugs', 0) ? 1 : 0;



                $selPlatforms = [];
                if ($request->variable('migration_platform_xenforo', 0)) {
                    $selPlatforms[] = 'xenforo';
                }
                if ($request->variable('migration_platform_vbulletin', 0)) {
                    $selPlatforms[] = 'vbulletin';
                }
                if ($request->variable('migration_platform_mybb', 0)) {
                    $selPlatforms[] = 'mybb';
                }
                if ($request->variable('migration_platform_smf', 0)) {
                    $selPlatforms[] = 'smf';
                }
                $migrationPlatformsStr = !empty($selPlatforms) ? implode(',', $selPlatforms) : 'xenforo,vbulletin,mybb,smf';

                // Derive pagination patterns consistently
                $patternForumPage = rtrim($patternForum, '/') . '/page-{page}/';
                $patternTopicPage = rtrim($patternTopic, '/') . '/page-{page}/';

                $submittedPatterns = [
                    'forum'      => $patternForum,
                    'forum_page' => $patternForumPage,
                    'topic'      => $patternTopic,
                    'topic_page' => $patternTopicPage,
                    'member'     => $patternMember,
                    'group'      => $patternGroup,
                ];

                // 1. Validate {id} placeholder requirement
                foreach (['forum', 'topic', 'member', 'group'] as $res) {
                    if (!str_contains($submittedPatterns[$res], '{id}')) {
                        $errors[] = sprintf($user->lang('SEO_ERR_MISSING_ID'), $user->lang('SEO_RES_' . strtoupper($res)));
                    }
                }

                // 2. Validate complete pattern set & conflict detection via RouteCacheCompiler
                if (empty($errors)) {
                    global $phpbb_root_path;

                    // Snapshot old config values for complete rollback safety
                    $oldConfigValues = [
                        'seo_permalink_preset'           => (string) ($config['seo_permalink_preset'] ?? 'modern'),
                        'phpbbseo_legacy_usu_enabled'    => (string) ($config['phpbbseo_legacy_usu_enabled'] ?? '0'),
                        'seo_migration_redirect_enabled' => (string) ($config['seo_migration_redirect_enabled'] ?? '0'),
                        'seo_migration_preserve_ids'     => (string) ($config['seo_migration_preserve_ids'] ?? '0'),
                        'seo_migration_platforms'        => (string) ($config['seo_migration_platforms'] ?? 'xenforo,vbulletin,mybb,smf'),
                        'seo_transliterate_slugs'        => (string) ($config['seo_transliterate_slugs'] ?? '0'),
                        'seo_pattern_forum'              => (string) ($config['seo_pattern_forum'] ?? '/forum/{slug}-{id}/'),
                        'seo_pattern_forum_page'         => (string) ($config['seo_pattern_forum_page'] ?? '/forum/{slug}-{id}/page-{page}/'),
                        'seo_pattern_topic'              => (string) ($config['seo_pattern_topic'] ?? '/topic/{slug}-{id}/'),
                        'seo_pattern_topic_page'         => (string) ($config['seo_pattern_topic_page'] ?? '/topic/{slug}-{id}/page-{page}/'),
                        'seo_pattern_member'             => (string) ($config['seo_pattern_member'] ?? '/member/{slug}-{id}/'),
                        'seo_pattern_group'              => (string) ($config['seo_pattern_group'] ?? '/group/{slug}-{id}/'),
                        'seo_prev_pattern_forum'         => (string) ($config['seo_prev_pattern_forum'] ?? '/forum/{slug}-{id}/'),
                        'seo_prev_pattern_forum_page'    => (string) ($config['seo_prev_pattern_forum_page'] ?? '/forum/{slug}-{id}/page-{page}/'),
                        'seo_prev_pattern_topic'         => (string) ($config['seo_prev_pattern_topic'] ?? '/topic/{slug}-{id}/'),
                        'seo_prev_pattern_topic_page'    => (string) ($config['seo_prev_pattern_topic_page'] ?? '/topic/{slug}-{id}/page-{page}/'),
                        'seo_prev_pattern_member'        => (string) ($config['seo_prev_pattern_member'] ?? '/member/{slug}-{id}/'),
                        'seo_prev_pattern_group'         => (string) ($config['seo_prev_pattern_group'] ?? '/group/{slug}-{id}/'),
                    ];

                    $prevPatterns = [
                        'forum'      => $oldConfigValues['seo_pattern_forum'],
                        'forum_page' => $oldConfigValues['seo_pattern_forum_page'],
                        'topic'      => $oldConfigValues['seo_pattern_topic'],
                        'topic_page' => $oldConfigValues['seo_pattern_topic_page'],
                        'member'     => $oldConfigValues['seo_pattern_member'],
                        'group'      => $oldConfigValues['seo_pattern_group'],
                    ];

                    // Snapshot current route cache file content
                    $storeDir = ($phpbb_root_path ?? './') . 'ext/phpbbseo/framework/store/';
                    $targetRouteFile = $storeDir . 'compiled_routes.php';
                    $oldRouteFileContent = file_exists($targetRouteFile) ? @file_get_contents($targetRouteFile) : null;

                    try {
                        // 1. Stage & compile new routes to verified artifact, atomically replace compiled_routes.php
                        $routeCompiler->compileAndDump($submittedPatterns, $prevPatterns, (bool) $legacyUsu);

                        // 2. Persist previously active patterns and new configuration to phpBB DB
                        foreach ($prevPatterns as $res => $prevVal) {
                            $config->set('seo_prev_pattern_' . $res, $prevVal);
                        }

                        $config->set('seo_permalink_preset', 'custom');
                        $config->set('phpbbseo_legacy_usu_enabled', (string) $legacyUsu);
                        $config->set('seo_migration_redirect_enabled', (string) $migrationRedirect);


                        $config->set('seo_migration_preserve_ids', (string) $migrationPreserve);
                        $config->set('seo_migration_platforms', $migrationPlatformsStr);
                        $config->set('seo_transliterate_slugs', (string) $transliterateSlugs);
                        $config->set('seo_pattern_forum', $patternForum);
                        $config->set('seo_pattern_forum_page', $patternForumPage);
                        $config->set('seo_pattern_topic', $patternTopic);
                        $config->set('seo_pattern_topic_page', $patternTopicPage);
                        $config->set('seo_pattern_member', $patternMember);
                        $config->set('seo_pattern_group', $patternGroup);

                        trigger_error($user->lang('SEO_PERMALINKS_SAVED') . adm_back_link($this->u_action));
                    } catch (\Throwable $e) {
                        // Complete bidirectional rollback: restore old config & restore old route cache
                        foreach ($oldConfigValues as $k => $v) {
                            $config->set($k, $v);
                        }

                        if ($oldRouteFileContent !== null) {
                            @file_put_contents($targetRouteFile, $oldRouteFileContent);
                        }

                        $errors[] = $e->getMessage();
                    }
                }
            }
        }

        // Current values
        $curForum  = $permalinkConfig->getPattern('forum');
        $curTopic  = $permalinkConfig->getPattern('topic');
        $curMember = $permalinkConfig->getPattern('member');
        $curGroup  = $permalinkConfig->getPattern('group');

        // Compile live previews
        $previewForum  = $this->generatePreview($patternCompiler, $curForum, 'example-forum', 12);
        $previewTopic  = $this->generatePreview($patternCompiler, $curTopic, 'example-topic', 345);
        $previewMember = $this->generatePreview($patternCompiler, $curMember, 'example-user', 27);
        $previewGroup  = $this->generatePreview($patternCompiler, $curGroup, 'example-group', 5);

        // Check if migration_id_map table exists safely
        $hasMigrationMapTable = false;
        try {
            $tablePrefix = $container->getParameter('core.table_prefix');
            if ($container->has('dbal.tools')) {
                $hasMigrationMapTable = (bool) $container->get('dbal.tools')->sql_table_exists($tablePrefix . 'migration_id_map');
            } else {
                $db = $container->get('dbal.conn');
                if (method_exists($db, 'sql_return_on_error')) {
                    $db->sql_return_on_error(true);
                }
                $r = $db->sql_query_limit('SELECT 1 FROM ' . $tablePrefix . 'migration_id_map', 1);
                if (method_exists($db, 'sql_return_on_error')) {
                    $db->sql_return_on_error(false);
                }
                if ($r) {
                    $db->sql_freeresult($r);
                    $hasMigrationMapTable = true;
                }
            }
        } catch (\Throwable) {
            $hasMigrationMapTable = false;
        }

        $migrationEnabled = (bool) ($config['seo_migration_redirect_enabled'] ?? false);
        $preserveIds      = (bool) ($config['seo_migration_preserve_ids'] ?? false);
        $curPlatformsRaw  = (string) ($config['seo_migration_platforms'] ?? 'xenforo,vbulletin,mybb,smf');
        $curPlatforms     = array_filter(array_map('trim', explode(',', strtolower($curPlatformsRaw))));

        $template->assign_vars([
            'TOKEN_SLUG'                   => '{slug}',
            'TOKEN_ID'                     => '{id}',
            'PATTERN_FORUM'                => $curForum,
            'PATTERN_TOPIC'                => $curTopic,
            'PATTERN_MEMBER'               => $curMember,
            'PATTERN_GROUP'                => $curGroup,
            'PREVIEW_FORUM'                => $previewForum,
            'PREVIEW_TOPIC'                => $previewTopic,
            'PREVIEW_MEMBER'               => $previewMember,
            'PREVIEW_GROUP'                => $previewGroup,
            'S_LEGACY_USU_ENABLED'         => (bool) ($config['phpbbseo_legacy_usu_enabled'] ?? false),
            'S_TRANSLITERATE_SLUGS'        => (bool) ($config['seo_transliterate_slugs'] ?? false),


            'S_MIGRATION_REDIRECT_ENABLED' => $migrationEnabled,
            'S_MIGRATION_PRESERVE_IDS'     => $preserveIds,
            'S_MIGRATION_XENFORO'          => in_array('xenforo', $curPlatforms, true),
            'S_MIGRATION_VBULLETIN'        => in_array('vbulletin', $curPlatforms, true),
            'S_MIGRATION_MYBB'             => in_array('mybb', $curPlatforms, true),
            'S_MIGRATION_SMF'              => in_array('smf', $curPlatforms, true),
            'S_MIGRATION_NO_MAP_WARNING'   => $migrationEnabled && !$hasMigrationMapTable && !$preserveIds,
            'S_ERROR'                      => !empty($errors),
            'ERROR_MSG'                    => implode('<br>', $errors),
            'U_ACTION'                     => $this->u_action,
        ]);
    }

    private function handleTitlesMeta($container, $user, $template, $request, $config): void
    {
        $this->tpl_name = '@phpbbseo_framework/acp_seo_titles_meta';
        $this->page_title = $user->lang('ACP_PHPBBSEO_TITLES_META');

        /** @var \phpbbseo\framework\Metadata\MetadataPatternRenderer $patternRenderer */
        $patternRenderer = $container->get('phpbbseo.framework.metadata.pattern_renderer');

        $errors = [];
        add_form_key('acp_seo_titles_meta');

        if ($request->is_set_post('submit')) {
            if (!check_form_key('acp_seo_titles_meta')) {
                $errors[] = $user->lang('FORM_INVALID');
            } else {
                $metaEnable         = $request->variable('meta_enable', 1) ? '1' : '0';
                $homeTitle          = trim($request->variable('home_title', '', true));
                $homeDesc           = trim($request->variable('home_desc', '', true));
                $forumTitle         = trim($request->variable('forum_title', '', true));
                $topicTitle         = trim($request->variable('topic_title', '', true));
                $memberTitle        = trim($request->variable('member_title', '', true));
                $descMaxLen         = $request->variable('desc_max_len', 155);

                if ($descMaxLen <= 0 || $descMaxLen > 500) {
                    $descMaxLen = 155;
                }

                // Basic validation: patterns must not contain raw script tags or control characters
                foreach (['home_title' => $homeTitle, 'forum_title' => $forumTitle, 'topic_title' => $topicTitle, 'member_title' => $memberTitle] as $field => $val) {
                    if (str_contains($val, '<script') || str_contains($val, '</script>')) {
                        $errors[] = sprintf($user->lang('SEO_ERR_INVALID_CHARS'), $field);
                    }
                }

                if (empty($errors)) {
                    // Snapshot old config values for complete rollback safety
                    $oldConfig = [
                        'seo_meta_enable'       => (string) ($config['seo_meta_enable'] ?? '1'),
                        'seo_meta_home_title'   => (string) ($config['seo_meta_home_title'] ?? '{board_name}'),
                        'seo_meta_home_desc'    => (string) ($config['seo_meta_home_desc'] ?? '{site_desc}'),
                        'seo_meta_forum_title'  => (string) ($config['seo_meta_forum_title'] ?? '{forum_name} - {board_name}'),
                        'seo_meta_topic_title'  => (string) ($config['seo_meta_topic_title'] ?? '{topic_title} - {board_name}'),
                        'seo_meta_member_title' => (string) ($config['seo_meta_member_title'] ?? '{username} - {board_name}'),
                        'seo_meta_desc_max_len' => (string) ($config['seo_meta_desc_max_len'] ?? '155'),
                    ];

                    try {
                        $config->set('seo_meta_enable', $metaEnable);
                        $config->set('seo_meta_home_title', $homeTitle !== '' ? $homeTitle : '{board_name}');
                        $config->set('seo_meta_home_desc', $homeDesc);
                        $config->set('seo_meta_forum_title', $forumTitle !== '' ? $forumTitle : '{forum_name} - {board_name}');
                        $config->set('seo_meta_topic_title', $topicTitle !== '' ? $topicTitle : '{topic_title} - {board_name}');
                        $config->set('seo_meta_member_title', $memberTitle !== '' ? $memberTitle : '{username} - {board_name}');
                        $config->set('seo_meta_desc_max_len', (string) $descMaxLen);

                        trigger_error($user->lang('SEO_TITLES_META_SAVED') . adm_back_link($this->u_action));
                    } catch (\Throwable $e) {
                        // Rollback config
                        foreach ($oldConfig as $k => $v) {
                            $config->set($k, $v);
                        }
                        $errors[] = $e->getMessage();
                    }
                }
            }
        }

        // Current values
        $curMetaEnable  = (string) ($config['seo_meta_enable'] ?? '1') === '1';
        $curHomeTitle   = (string) ($config['seo_meta_home_title'] ?? '{board_name}');
        $curHomeDesc    = (string) ($config['seo_meta_home_desc'] ?? '{site_desc}');
        $curForumTitle  = (string) ($config['seo_meta_forum_title'] ?? '{forum_name} - {board_name}');
        $curTopicTitle  = (string) ($config['seo_meta_topic_title'] ?? '{topic_title} - {board_name}');
        $curMemberTitle = (string) ($config['seo_meta_member_title'] ?? '{username} - {board_name}');
        $curDescMaxLen  = (int) ($config['seo_meta_desc_max_len'] ?? 155);

        $boardName = (string) ($config['sitename'] ?? 'My Board');
        $siteDesc  = (string) ($config['site_desc'] ?? 'A vibrant community forum');

        // Authoritative Server-side Previews using MetadataPatternRenderer
        $previewHomeTitle   = $patternRenderer->render($curHomeTitle, ['board_name' => $boardName, 'site_desc' => $siteDesc], 1, '');
        $previewHomeDesc    = $patternRenderer->render($curHomeDesc, ['board_name' => $boardName, 'site_desc' => $siteDesc], 1, '');
        $previewForumTitle  = $patternRenderer->render($curForumTitle, ['board_name' => $boardName, 'forum_name' => 'General Discussion', 'forum_id' => 2], 1, '');
        $previewTopicTitle  = $patternRenderer->render($curTopicTitle, ['board_name' => $boardName, 'topic_title' => 'Sample Topic Title', 'topic_id' => 4, 'forum_name' => 'General Discussion'], 1, '');
        $previewMemberTitle = $patternRenderer->render($curMemberTitle, ['board_name' => $boardName, 'username' => 'admin', 'user_id' => 2], 1, '');

        $template->assign_vars([
            'S_META_ENABLE'        => $curMetaEnable,
            'HOME_TITLE'           => $curHomeTitle,
            'HOME_DESC'            => $curHomeDesc,
            'FORUM_TITLE'          => $curForumTitle,
            'TOPIC_TITLE'          => $curTopicTitle,
            'MEMBER_TITLE'         => $curMemberTitle,
            'DESC_MAX_LEN'         => $curDescMaxLen,
            'PREVIEW_HOME_TITLE'   => $previewHomeTitle,
            'PREVIEW_HOME_DESC'    => $previewHomeDesc,
            'PREVIEW_FORUM_TITLE'  => $previewForumTitle,
            'PREVIEW_TOPIC_TITLE'  => $previewTopicTitle,
            'PREVIEW_MEMBER_TITLE' => $previewMemberTitle,
            'TOKEN_BOARD_NAME'     => '{board_name}',
            'TOKEN_SITE_DESC'      => '{site_desc}',
            'TOKEN_PAGE'           => '{page}',
            'TOKEN_FORUM_NAME'     => '{forum_name}',
            'TOKEN_FORUM_ID'       => '{forum_id}',
            'TOKEN_TOPIC_TITLE'    => '{topic_title}',
            'TOKEN_TOPIC_ID'       => '{topic_id}',
            'TOKEN_USERNAME'       => '{username}',
            'TOKEN_USER_ID'        => '{user_id}',
            'S_ERROR'              => !empty($errors),
            'ERROR_MSG'            => implode('<br>', $errors),
            'U_ACTION'             => $this->u_action,
        ]);
    }

    private function handleSitemap($container, $user, $template, $request, $config): void
    {
        $this->tpl_name = '@phpbbseo_framework/acp_seo_sitemap';
        $this->page_title = $user->lang('ACP_PHPBBSEO_SITEMAP');

        /** @var \phpbbseo\framework\Sitemap\SitemapRepository $repository */
        $repository = $container->get('phpbbseo.framework.sitemap.repository');
        /** @var \phpbbseo\framework\Sitemap\SitemapUrlGenerator $urlGenerator */
        $urlGenerator = $container->get('phpbbseo.framework.sitemap.url_generator');

        $errors = [];

        if ($request->is_set_post('submit')) {
            if (!check_form_key('pseo_sitemap_form')) {
                $errors[] = $user->lang('FORM_INVALID');
            } else {
                $sitemapEnable = $request->variable('sitemap_enable', 0) ? '1' : '0';
                $urlsPerFile   = $request->variable('urls_per_file', 50000);

                if ($urlsPerFile < 100 || $urlsPerFile > 50000) {
                    $errors[] = $user->lang('SEO_ERR_SITEMAP_CHUNK_SIZE');
                }

                if (empty($errors)) {
                    $oldConfig = [
                        'seo_sitemap_enable'        => (string) ($config['seo_sitemap_enable'] ?? '1'),
                        'seo_sitemap_urls_per_file' => (string) ($config['seo_sitemap_urls_per_file'] ?? '50000'),
                    ];

                    try {
                        $config->set('seo_sitemap_enable', $sitemapEnable);
                        $config->set('seo_sitemap_urls_per_file', (string) $urlsPerFile);

                        $repository->purgeStatsCache();

                        trigger_error($user->lang('SEO_SITEMAP_SAVED') . adm_back_link($this->u_action));
                    } catch (\Throwable $e) {
                        foreach ($oldConfig as $k => $v) {
                            $config->set($k, $v);
                        }
                        $errors[] = $e->getMessage();
                    }
                }
            }
        }

        if ($request->is_set_post('action_backfill_step')) {
            $jsonResponse = new \phpbb\json_response();
            if (!check_form_key('pseo_sitemap_rebuild')) {
                http_response_code(400);
                $jsonResponse->send(['success' => false, 'error' => $user->lang('FORM_INVALID')]);
            }

            /** @var \phpbbseo\framework\Backfill\SlugBackfillManager $backfillManager */
            $backfillManager = $container->get('phpbbseo.framework.backfill.manager');
            $lastId = max(0, (int) $request->variable('last_id', 0));
            $batchSize = min(max((int) $request->variable('batch_size', 500), 1), 1000);

            try {
                $res = $backfillManager->backfillBatch('topic', $lastId, $batchSize, true);
                $jsonResponse->send([
                    'success'   => true,
                    'processed' => $res->processed,
                    'last_id'   => $res->lastId,
                    'remaining' => $res->remaining,
                    'completed' => $res->completed,
                    'elapsed'   => $res->elapsed,
                ]);
            } catch (\phpbbseo\framework\Backfill\Exception\BackfillLockException $e) {
                http_response_code(409);
                $jsonResponse->send(['success' => false, 'error' => $e->getMessage(), 'locked' => true]);
            } catch (\Throwable $e) {
                http_response_code(500);
                $jsonResponse->send(['success' => false, 'error' => $e->getMessage()]);
            }
        }

        $curSitemapEnable = (string) ($config['seo_sitemap_enable'] ?? '1') === '1';
        $curUrlsPerFile   = (int) ($config['seo_sitemap_urls_per_file'] ?? 50000);

        $stats = $repository->getSitemapStats($curUrlsPerFile);
        $sitemapUrl = $urlGenerator->getBoardUrl() . 'sitemap.xml';

        $backfillEndpoint = '';
        if ($container->has('controller.helper')) {
            try {
                /** @var \phpbb\controller\helper $controllerHelper */
                $controllerHelper = $container->get('controller.helper');
                $backfillEndpoint = $controllerHelper->route('phpbbseo_framework_acp_backfill', [], true, $user->session_id);
            } catch (\Throwable $e) {
                $backfillEndpoint = $this->u_action;
            }
        } else {
            $backfillEndpoint = $this->u_action;
        }

        $template->assign_vars([
            'S_SITEMAP_ENABLE'    => $curSitemapEnable,
            'URLS_PER_FILE'       => $curUrlsPerFile,
            'SITEMAP_URL'         => $sitemapUrl,
            'STAT_FORUMS'         => number_format($stats['public_forums']),
            'STAT_TOPICS'         => number_format($stats['public_topics']),
            'STAT_FILES'          => number_format($stats['topic_files']),
            'STAT_MISSING'        => number_format($stats['missing_slugs']),
            'NUM_MISSING_RAW'     => (int) $stats['missing_slugs'],
            'S_HAS_MISSING_SLUGS' => ((int) $stats['missing_slugs'] > 0),
            'U_BACKFILL_ENDPOINT' => $backfillEndpoint,
            'U_BACKFILL_ACTION'   => $this->u_action,
            'S_ERROR'             => !empty($errors),
            'ERROR_MSG'           => implode('<br>', $errors),
            'U_ACTION'            => $this->u_action,
        ]);

        add_form_key('pseo_sitemap_form');
        add_form_key('pseo_sitemap_rebuild', '_REBUILD');


    }

    private function handleSafeUninstall($container, $user, $template, $request, $config): void
    {
        $this->tpl_name = '@phpbbseo_framework/acp_seo_safe_uninstall';
        $this->page_title = $user->lang('ACP_PHPBBSEO_SAFE_UNINSTALL');

        /** @var \phpbbseo\framework\SafeUninstall\SafeUninstallManager $safeUninstall */
        $safeUninstall = $container->get('phpbbseo.framework.safe_uninstall.manager');

        $successMsg = '';
        $errorMsg = '';

        if ($request->is_set_post('action_prepare')) {
            if (!check_form_key('acp_seo_safe_uninstall')) {
                $errorMsg = $user->lang('FORM_INVALID');
            } else {
                try {
                    $safeUninstall->prepare();
                    $successMsg = $user->lang('SEO_SAFE_UNINSTALL_PREPARED_SUCCESS');
                } catch (\Throwable $e) {
                    $errorMsg = $e->getMessage();
                }
            }
        } elseif ($request->is_set_post('action_restore')) {
            if (!check_form_key('acp_seo_safe_uninstall')) {
                $errorMsg = $user->lang('FORM_INVALID');
            } else {
                try {
                    $safeUninstall->restore();
                    $successMsg = $user->lang('SEO_SAFE_UNINSTALL_RESTORED_SUCCESS');
                } catch (\Throwable $e) {
                    $errorMsg = $e->getMessage();
                }
            }
        }

        $analysis = $safeUninstall->analyze();

        $template->assign_vars([
            'ACTIVE_PRESET'        => $analysis['active_preset'],
            'S_IS_REVERSIBLE'      => $analysis['is_reversible'],
            'REVERSIBLE_COUNT'     => $analysis['reversible_count'],
            'TOTAL_FAMILIES'       => $analysis['total_families'],
            'BOARD_BASE_PATH'      => $analysis['board_base_path'],
            'S_HTACCESS_EXISTS'    => $analysis['htaccess_exists'],
            'S_HTACCESS_WRITABLE'  => $analysis['htaccess_writable'],
            'S_IS_PREPARED'        => $analysis['is_prepared'],
            'HTACCESS_RULES'       => utf8_htmlspecialchars($safeUninstall->generateHtaccessRules()),
            'NGINX_RULES'          => utf8_htmlspecialchars($safeUninstall->generateNginxRules()),
            'S_SUCCESS'            => !empty($successMsg),
            'SUCCESS_MSG'          => $successMsg,
            'S_ERROR'              => !empty($errorMsg),
            'ERROR_MSG'            => $errorMsg,
            'U_ACTION'             => $this->u_action,
        ]);

        add_form_key('acp_seo_safe_uninstall');
    }

    private function generatePreview(UrlPatternCompiler $compiler, string $pattern, string $slug, int $id): string
    {
        try {
            $compiled = $compiler->compile($pattern, ['id']);
            return $compiled->generate(['id' => $id, 'slug' => $slug]);
        } catch (\Throwable) {
            return $pattern;
        }
    }
}
