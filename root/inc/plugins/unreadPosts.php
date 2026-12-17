<?php
/**
 * This file is part of View Unread Posts plugin for MyBB.
 * Copyright (C) Lukasz Tkacz <lukasamd@gmail.com>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Lesser General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU Lesser General Public License for more details.
 *
 * You should have received a copy of the GNU Lesser General Public License
 * along with this program.  If not, see <http://www.gnu.org/licenses/>.
 *
 */

/**
 * Disallow direct access to this file for security reasons
 *
 */
if (!defined("IN_MYBB")) {
    exit;
}

/**
 * Add plugin hooks
 *
 */
$plugins->add_hook('global_start', ['unreadPosts', 'addHooks']);
$plugins->add_hook('datahandler_user_insert', ['unreadPosts', 'setNewUserLastmark']);
$plugins->add_hook('xmlhttp', ['unreadPosts', 'xmlhttpMarkThread']);
$plugins->add_hook('xmlhttp', ['unreadPosts', 'xmlhttpGetUnreads']);
$plugins->add_hook('admin_config_plugins_begin', ['unreadPosts', 'showLegacyCorePatchNotice']);

/**
 * Standard MyBB info function
 *
 */
function unreadPosts_info()
{
    global $lang;

    $lang->load("unreadPosts");
    return [
        'name' => $lang->unreadPostsName,
        'description' => $lang->unreadPostsDesc,
        'website' => 'https://tkacz.pro',
        'author' => 'Lukasz Tkacz',
        'authorsite' => 'https://tkacz.pro',
        'version' => '2.0.1',
        'guid' => '',
        'compatibility' => '18*',
        'codename' => 'view_unread_posts',
    ];
}

/**
 * Standard MyBB installation functions
 *
 */
function unreadPosts_install()
{
    require_once __DIR__ . '/unreadPosts.settings.php';
    require_once __DIR__ . '/unreadPosts.tpl.php';
    unreadPostsInstaller::install();
    unreadPostsActivator::installTemplates();
}

function unreadPosts_is_installed()
{
    global $mybb;
    return (isset($mybb->settings['unreadPostsExceptions']));
}

function unreadPosts_uninstall()
{
    require_once __DIR__ . '/unreadPosts.tpl.php';
    require_once __DIR__ . '/unreadPosts.settings.php';
    unreadPostsActivator::uninstallTemplates();
    unreadPostsInstaller::uninstall();
}

/**
 * Standard MyBB activation functions
 *
 */
function unreadPosts_activate()
{
    require_once __DIR__ . '/unreadPosts.tpl.php';
    unreadPostsActivator::activate();
}

function unreadPosts_deactivate()
{
    require_once __DIR__ . '/unreadPosts.tpl.php';
    unreadPostsActivator::deactivate();
}

/**
 * Plugin Class
 *
 */
class unreadPosts
{
    // SQL Where Statement
    private static $where = '';

    // Current forum ID (when FidMode is enabled)
    private static $fid = 0;

    // Thread read time
    private static $readTime = 0;

    // Stored thread/forum read state before MyBB core marks the thread read.
    private static $hadThreadRead = false;
    private static $threadReadTime = 0;
    private static $forumReadTime = 0;
    private static $hadForumRead = false;
    private static $parentForumReads = [];

    // Thread last post time
    private static $lastPostTime = 0;

    // Is post already marked as read
    private static $already_marked = false;

    // SQL Query Limit
    private static $limit = 0;

    // Setting defaults used before install or during upgrades.
    private static $defaults = [
        'Exceptions' => '',
        'StatusActionUnread' => '1',
        'StatusPostbitMark' => '1',
        'StatusCounter' => '1',
        'CounterRefresh' => '1',
        'CounterRefreshInterval' => '30',
        'Limit' => '500',
        'StatusMoved' => '0',
        'StatusCounterHide' => '0',
        'CounterPages' => 'index.php',
        'MarkAllReadLink' => '1',
        'ThreadStartDate' => '1',
        'FidMode' => '0',
    ];


    /**
     * Add all needed hooks
     *
     */
    public static function addHooks()
    {
        global $db, $mybb, $plugins, $templatelist;

        // Always initialize search result template placeholders (prevents PHP 8 warnings for guests)
        $plugins->add_hook('search_results_thread', ['unreadPosts', 'modifySearchResultThread']);

        $uid = self::getUserValue('uid');
        if ($uid <= 0) {
            return;
        }

        // Pre-cache templates for registered users before global.php caches $templatelist
        $extraTemplates = 'unreadPosts_link,unreadPosts_counter,unreadPosts_linkCounter,unreadPosts_noData';
        if (defined('THIS_SCRIPT') && THIS_SCRIPT === 'showthread.php') {
            $extraTemplates .= ',unreadPosts_postbit,unreadPosts_threadCSSCode';
        }
        if (defined('THIS_SCRIPT') && THIS_SCRIPT === 'search.php') {
            $extraTemplates .= ',unreadPosts_markAllReadLink,unreadPosts_threadStartDate,unreadPosts_threadCSSCode';
        }
        if (!empty($templatelist)) {
            $templatelist .= ',' . $extraTemplates;
        } else {
            $templatelist = $extraTemplates;
        }

        // Require database read tracking (threadreadcut > 0)
        $hasReadCut = !empty($mybb->settings['threadreadcut']) && (int)$mybb->settings['threadreadcut'] > 0;
        if (!$hasReadCut) {
            return;
        }

        // Enable fid mode?
        if (self::getConfig('FidMode')) {
            self::$fid = self::getInput('fid', MyBB::INPUT_INT);
            if (!self::$fid) {
                $tid = self::getInput('tid', MyBB::INPUT_INT);
                if ($tid > 0) {
                    $result = $db->simple_select('threads', 'fid', "tid='{$tid}'");
                    self::$fid = (int)$db->fetch_field($result, 'fid');
                }
            }
            if (!self::$fid) {
                $pid = self::getInput('pid', MyBB::INPUT_INT);
                if ($pid > 0) {
                    $result = $db->simple_select('posts', 'fid', "pid='{$pid}'");
                    self::$fid = (int)$db->fetch_field($result, 'fid');
                }
            }
        }

        $mybb->user['lastmark'] = self::getEffectiveLastmark();

        $plugins->add_hook('misc_markread_end', ['unreadPosts', 'updateLastmark']);
        $plugins->add_hook('misc_markread_forum', ['unreadPosts', 'cleanupForumReadData']);

        $plugins->add_hook('postbit', ['unreadPosts', 'analyzePostbit']);
        $plugins->add_hook('showthread_start', ['unreadPosts', 'getReadTime']);
        $plugins->add_hook('showthread_linear', ['unreadPosts', 'markShowthreadLinear']);
        $plugins->add_hook('showthread_threaded', ['unreadPosts', 'markShowthreadLinear']);

        $plugins->add_hook('datahandler_post_insert_post_end', ['unreadPosts', 'newThreadOrReplyMark']);
        $plugins->add_hook('datahandler_post_insert_thread_end', ['unreadPosts', 'newThreadOrReplyMark']);

        $plugins->add_hook('global_end', ['unreadPosts', 'actionNewpost']);
        $plugins->add_hook('pre_output_page', ['unreadPosts', 'modifyOutput']);

        $plugins->add_hook('search_start', ['unreadPosts', 'doSearch']);
    }


    /**
     * Redirect to first unread post in topic
     *
     */
    public static function actionNewpost()
    {
        global $db, $lang, $mybb, $thread;

        $action = self::getInput('action');
        $tid = self::getInput('tid', MyBB::INPUT_INT);

        // Change action for disabled mode, wrong script/action, or disabled DB read tracking
        if (!self::getConfig('StatusActionUnread') || !$tid || !defined('THIS_SCRIPT') || THIS_SCRIPT !== 'showthread.php' || $action !== 'lastpost' || empty($mybb->settings['threadreadcut'])) {
            return;
        }

        $lang->load('showthread');

        // Get thread data
        $thread = get_thread($tid);
        if (empty($thread['tid'])) {
            error($lang->error_invalidthread);
        }

        // Let showthread.php handle moved-thread redirect stubs
        if (strpos((string)$thread['closed'], 'moved|') === 0) {
            return;
        }

        $fid = (int)$thread['fid'];
        $forum = get_forum($fid);
        if (!$forum || $forum['type'] !== 'f') {
            error($lang->error_invalidforum);
        }

        $forumpermissions = forum_permissions($fid);
        if (empty($forumpermissions['canview']) || empty($forumpermissions['canviewthreads'])) {
            error_no_permission();
        }

        $uid = self::getUserValue('uid');
        if (!empty($forumpermissions['canonlyviewownthreads']) && (int)$thread['uid'] !== $uid) {
            error_no_permission();
        }

        if (!forum_password_validated($forum, true, true)) {
            return;
        }

        // Match showthread.php visibility checks for unapproved/deleted threads and posts
        $ismod = is_moderator($fid);
        $canViewUnapproved = $ismod && is_moderator($fid, 'canviewunapprove');
        $canViewDeleted = $ismod && is_moderator($fid, 'canviewdeleted');

        $visibleStates = ['1'];
        if ($canViewDeleted) {
            $visibleStates[] = '-1';
        }
        if ($canViewUnapproved) {
            $visibleStates[] = '0';
        }

        $ownUnapprovedAllowed = !empty($mybb->settings['showownunapproved']) && (int)$thread['visible'] === 0 && (int)$thread['uid'] === $uid;

        if (((int)$thread['visible'] !== 1 && !$ismod && !$ownUnapprovedAllowed)
            || ((int)$thread['visible'] === 0 && !$canViewUnapproved && !$ownUnapprovedAllowed)
            || ((int)$thread['visible'] === -1 && !$canViewDeleted)) {
            error($lang->error_invalidthread);
        }

        $visibleCondition = 'visible IN (' . implode(',', $visibleStates) . ')';
        if (!empty($mybb->settings['showownunapproved']) && $uid > 0) {
            $visibleonly = " AND ({$visibleCondition} OR (visible=0 AND uid='{$uid}'))";
        } else {
            $visibleonly = " AND {$visibleCondition}";
        }

        // Get read data using explicit tid and fid
        self::getReadTime((int)$thread['tid'], $fid);

        // Next, find the proper pid to link to.
        $options = [
            'limit_start' => 0,
            'limit' => 1,
            'order_by' => 'dateline, pid',
            'order_dir' => 'asc',
        ];

        // Get oldest unread post
        $query = $db->simple_select(
            'posts',
            'pid',
            "tid='{$thread['tid']}' AND dateline > '" . (int)self::$readTime . "'{$visibleonly}",
            $options
        );
        $newpost = $db->fetch_array($query);

        if (!empty($newpost['pid'])) {
            $highlight = '';
            $highlightInput = self::getInput('highlight');
            if ($highlightInput !== '') {
                $string = '&';
                $seoSupport = isset($_SERVER['SEO_SUPPORT']) ? (int)$_SERVER['SEO_SUPPORT'] : 0;
                if ($mybb->settings['seourls'] == 'yes' || ($mybb->settings['seourls'] == 'auto' && $seoSupport == 1)) {
                    $string = '?';
                }

                $highlight = $string . 'highlight=' . urlencode($highlightInput);
            }

            header('Location: ' . htmlspecialchars_decode(get_post_link($newpost['pid'], $thread['tid'])) . $highlight . "#pid{$newpost['pid']}");
            exit;
        }
    }


    /**
     * Action to mark thread read by xmlhttp
     *
     */
    public static function xmlhttpMarkThread()
    {
        global $mybb;

        if (self::getInput('action') !== 'unreadPosts_markThread') {
            return;
        }

        header('Content-type: application/json; charset=UTF-8');

        $isBoardClosed = !empty($mybb->settings['boardclosed']) && empty($mybb->usergroup['canviewboardclosed']);
        $uid = self::getUserValue('uid');
        $tid = self::getInput('tid', MyBB::INPUT_INT);

        if ($isBoardClosed
            || $uid <= 0
            || empty($mybb->settings['threadreadcut'])
            || $mybb->request_method !== 'post'
            || verify_post_check(self::getInput('my_post_key'), true) !== true
            || $tid <= 0) {
            http_response_code(403);
            echo json_encode(['ok' => false]);
            exit;
        }

        $thread = get_thread($tid);
        if (empty($thread['tid']) || empty($thread['fid'])) {
            http_response_code(403);
            echo json_encode(['ok' => false]);
            exit;
        }

        $fid = (int)$thread['fid'];
        $forum = get_forum($fid);
        if (!$forum || $forum['type'] !== 'f') {
            http_response_code(403);
            echo json_encode(['ok' => false]);
            exit;
        }

        $forumpermissions = forum_permissions($fid);
        if (empty($forumpermissions['canview']) || empty($forumpermissions['canviewthreads'])) {
            http_response_code(403);
            echo json_encode(['ok' => false]);
            exit;
        }

        if (!empty($forumpermissions['canonlyviewownthreads']) && (int)$thread['uid'] !== $uid) {
            http_response_code(403);
            echo json_encode(['ok' => false]);
            exit;
        }

        if (!forum_password_validated($forum, true, true)) {
            http_response_code(403);
            echo json_encode(['ok' => false]);
            exit;
        }

        $ismod = is_moderator($fid);
        $canViewUnapproved = $ismod && is_moderator($fid, 'canviewunapprove');
        $canViewDeleted = $ismod && is_moderator($fid, 'canviewdeleted');
        $ownUnapprovedAllowed = !empty($mybb->settings['showownunapproved']) && (int)$thread['visible'] === 0 && (int)$thread['uid'] === $uid;

        if (((int)$thread['visible'] !== 1 && !$ismod && !$ownUnapprovedAllowed)
            || ((int)$thread['visible'] === 0 && !$canViewUnapproved && !$ownUnapprovedAllowed)
            || ((int)$thread['visible'] === -1 && !$canViewDeleted)) {
            http_response_code(403);
            echo json_encode(['ok' => false]);
            exit;
        }

        self::markThreadRead($thread['tid'], $fid, TIME_NOW, true);
        echo json_encode(['ok' => true]);
        exit;
    }


    /**
     * Action for ajax request to update counter
     *
     */
    public static function xmlhttpGetUnreads()
    {
        global $lang, $mybb, $templates;

        if (self::getInput('action') !== 'unreadPosts_getUnreads') {
            return;
        }

        $isBoardClosed = !empty($mybb->settings['boardclosed']) && empty($mybb->usergroup['canviewboardclosed']);
        if ($isBoardClosed || self::getUserValue('uid') <= 0 || empty($mybb->settings['threadreadcut'])) {
            http_response_code(403);
            exit;
        }

        if (!self::getConfig('StatusCounter')) {
            http_response_code(204);
            exit;
        }

        $lang->load('unreadPosts');
        $templates->cache('unreadPosts_link,unreadPosts_counter,unreadPosts_linkCounter,unreadPosts_noData');

        self::$fid = self::getConfig('FidMode') ? self::getInput('fid', MyBB::INPUT_INT) : 0;

        $content = self::renderUnreadLink(true);

        header('Content-type: text/html; charset=UTF-8');
        echo $content;
        exit;
    }


    /**
     * Get post dateline and show indicator if enabled
     *
     * @param array $post Actual post data
     * @return array Updated post data
     */
    public static function analyzePostbit(&$post)
    {
        global $lang, $templates;
        static $tpl_indicator = null;

        if (!defined('THIS_SCRIPT') || THIS_SCRIPT !== 'showthread.php') {
            return $post;
        }

        // Save last seen post dateline
        if (!empty($post['dateline']) && (int)$post['dateline'] > self::$lastPostTime) {
            self::$lastPostTime = (int)$post['dateline'];
        }

        // Is marker enabled?
        if (!self::getConfig('StatusPostbitMark')) {
            return $post;
        }

        // Generate indicator for template
        $post['is_unread'] = '';
        if (!empty($post['dateline']) && self::$readTime < (int)$post['dateline'] && isset($post['posturl'])) {
            if ($tpl_indicator === null) {
                if (empty($lang->unreadPostsMarker)) {
                    $lang->load('unreadPosts');
                }
                eval("\$tpl_indicator = \"" . $templates->get("unreadPosts_postbit") . "\";");
            }

            $post['posturl'] = str_replace('<!-- IS_UNREAD -->', $tpl_indicator, $post['posturl']);
        }

        return $post;
    }


    /**
     * Compare last post time with thread read time and update or revert it.
     *
     */
    public static function markShowthreadLinear()
    {
        global $db, $fid, $mybb, $thread, $tid;

        $tid = (int)$tid ?: (!empty($thread['tid']) ? (int)$thread['tid'] : 0);
        $fid = (int)$fid ?: (!empty($thread['fid']) ? (int)$thread['fid'] : 0);
        $uid = self::getUserValue('uid');

        if (!$tid || !$fid || !$uid || empty($mybb->settings['threadreadcut'])) {
            return;
        }

        $threadLastPost = !empty($thread['lastpost']) ? (int)$thread['lastpost'] : 0;

        if (self::$lastPostTime > self::$readTime) {
            self::markThreadRead($tid, $fid, self::$lastPostTime, false);
            self::$already_marked = true;

            if ($threadLastPost > self::$lastPostTime) {
                add_shutdown(['unreadPosts', 'restoreForumReadTime'], [$fid]);
            } elseif (self::fetchForumUnreadCount($fid) === 0) {
                require_once MYBB_ROOT . 'inc/functions_indicators.php';
                mark_forum_read($fid);
            }
        } elseif ($threadLastPost > self::$readTime) {
            // Core mark_thread_read() already wrote TIME_NOW; restore prior thread read state
            if (self::$hadThreadRead && self::$threadReadTime > 0) {
                self::markThreadRead($tid, $fid, self::$threadReadTime, false);
            } else {
                $db->delete_query('threadsread', "tid = '{$tid}' AND uid = '{$uid}'");
            }

            add_shutdown(['unreadPosts', 'restoreForumReadTime'], [$fid]);
        }
    }


    /**
     * Insert plugin read data for new reply / new thread action.
     *
     */
    public static function newThreadOrReplyMark($data)
    {
        if (empty($data->pid)) {
            return;
        }

        if (isset($data->return_values['visible']) && (int)$data->return_values['visible'] === -2) {
            return;
        }

        $post = get_post($data->pid);
        if (empty($post['tid']) || empty($post['fid'])) {
            return;
        }

        if ((int)$post['visible'] === -2 || (int)$post['uid'] !== self::getUserValue('uid')) {
            return;
        }

        $newTime = max(TIME_NOW, (int)$post['dateline']);
        self::$readTime = $newTime;
        self::markThreadRead($post['tid'], $post['fid'], $newTime, true);
        self::$already_marked = true;
    }


    /**
     * Set initial lastmark during user insertion (registration / ACP / UserDataHandler).
     *
     */
    public static function setNewUserLastmark(&$userhandler)
    {
        if (isset($userhandler->user_insert_data) && is_array($userhandler->user_insert_data)) {
            $userhandler->user_insert_data['lastmark'] = TIME_NOW;
        }
    }


    /**
     * Update user lastmark field after mark all forums read.
     *
     */
    public static function updateLastmark()
    {
        global $db, $mybb;

        $uid = self::getUserValue('uid');
        if ($uid <= 0) {
            return;
        }

        $time = TIME_NOW;
        $db->update_query('users', ['lastmark' => $time], "uid = '{$uid}'");
        $mybb->user['lastmark'] = $time;

        // Delete old per-thread read data; forumsread is updated by mark_all_forums_read().
        $db->delete_query('threadsread', "uid = '{$uid}'");
    }


    /**
     * Delete redundant per-thread read data after a forum is marked read.
     *
     */
    public static function cleanupForumReadData()
    {
        global $db;

        $fid = self::getInput('fid', MyBB::INPUT_INT);
        $uid = self::getUserValue('uid');
        if (!$fid || !$uid) {
            return;
        }

        $db->delete_query(
            'threadsread',
            "uid = '{$uid}' AND tid IN (SELECT tid FROM " . TABLE_PREFIX . "threads WHERE fid = '{$fid}')"
        );
    }


    /**
     * Search for threads ids with unreads posts
     *
     */
    public static function doSearch()
    {
        global $db, $lang, $plugins;

        if (self::getInput('action') !== 'unreads') {
            return;
        }

        // Prepare sql statements
        $where = self::buildSQLWhere();
        $uid = self::getUserValue('uid');

        // Make a query to search topics with unread posts
        $sql = "SELECT t.tid
                FROM " . TABLE_PREFIX . "threads t
                LEFT JOIN " . TABLE_PREFIX . "threadsread tr ON (tr.uid = {$uid} AND t.tid = tr.tid)
                LEFT JOIN " . TABLE_PREFIX . "forumsread fr ON (fr.uid = {$uid} AND t.fid = fr.fid)
                WHERE {$where}
                    AND " . self::getUnreadDatelineWhere('t.lastpost') . "
                ORDER BY t.lastpost DESC
                LIMIT 500";
        $result = $db->query($sql);

        // Build unread topics list
        $tids = [];
        while ($row = $db->fetch_array($result)) {
            $tids[] = (int)$row['tid'];
        }

        if (empty($tids)) {
            error($lang->error_nosearchresults);
        }

        $queryCache = 't.tid IN (' . implode(',', $tids) . ')';

        // Use MyBB built-in search engine system
        $sid = md5(uniqid((string)microtime(), true));
        $searcharray = [
            'sid' => $db->escape_string($sid),
            'uid' => $uid,
            'dateline' => TIME_NOW,
            'ipaddress' => self::getPackedIpAddress(),
            'threads' => '',
            'posts' => '',
            'resulttype' => 'threads',
            'querycache' => $db->escape_string($queryCache),
            'keywords' => '',
        ];

        $plugins->run_hooks('search_do_search_process');
        $db->insert_query('searchlog', $searcharray);
        redirect("search.php?action=results&sid={$sid}", $lang->redirect_searchresults);
    }


    /**
     * Add thread start date and mark-read hooks to search results
     *
     */
    public static function modifySearchResultThread()
    {
        global $last_read, $mybb, $thread, $templates;

        $thread['unreadPosts_thread'] = '';
        $thread['startdate'] = '';

        // Change class for xmlhttp
        if (self::getUserValue('uid') > 0 && !empty($mybb->settings['threadreadcut'])) {
            $effectiveLastRead = max((int)$last_read, self::getEffectiveLastmark());
            if (!empty($thread['lastpost']) && (int)$thread['lastpost'] > $effectiveLastRead) {
                $thread['unreadPosts_thread'] = " thread_unread\" id=\"thread{$thread['tid']}";
            }
        }

        // Modify start date
        if (self::getConfig('ThreadStartDate') && isset($thread['dateline'])) {
            $thread['startdate_date'] = my_date($mybb->settings['dateformat'], $thread['dateline']);
            $thread['startdate_time'] = my_date($mybb->settings['timeformat'], $thread['dateline']);

            eval("\$thread['startdate'] .= \"" . $templates->get("unreadPosts_threadStartDate") . "\";");
        }
    }


    /**
     * Inject CSS, JS, mark-all link, and unread posts counter/link into page output
     *
     * @param string $content Page content
     * @return string Modified page content
     */
    public static function modifyOutput(&$content)
    {
        global $lang, $mybb, $postcount, $templates, $threadcount;
        $lang->load('unreadPosts');

        // Post marker CSS
        if (strpos($content, '<!-- UNREADPOSTS_CSS -->') !== false) {
            $css_code = '';
            if (defined('THIS_SCRIPT') && (THIS_SCRIPT === 'showthread.php' || THIS_SCRIPT === 'search.php')) {
                eval("\$css_code = \"" . $templates->get("unreadPosts_threadCSSCode") . "\";");
            }
            $content = str_replace('<!-- UNREADPOSTS_CSS -->', $css_code, $content);
        }

        // Add code for ajax refresh & search mark-as-read
        if (strpos($content, '<!-- UNREADPOSTS_JS -->') !== false) {
            $enableAjax = self::isPageCounterAllowed()
                && self::getConfig('CounterRefresh')
                && self::getConfig('StatusCounter');
            $needsJs = $enableAjax || (defined('THIS_SCRIPT') && THIS_SCRIPT === 'search.php');

            $code = '';
            if ($needsJs) {
                $assetUrl = rtrim(!empty($mybb->asset_url) ? $mybb->asset_url : (string)$mybb->settings['bburl'], '/');
                $bburl = rtrim((string)$mybb->settings['bburl'], '/');
                $scriptSrc = ($assetUrl !== '' ? $assetUrl . '/' : '') . 'jscripts/unreadPosts.js?ver=201';
                $rawInterval = (int)self::getConfig('CounterRefreshInterval');
                $interval = $rawInterval > 0 ? max(5, $rawInterval) : 30;
                $postKeyJs = json_encode((string)$mybb->post_code, JSON_HEX_TAG);
                $rootUrlJs = json_encode($bburl, JSON_HEX_TAG);
                $fidJs = self::getConfig('FidMode') ? (int)self::$fid : 0;

                $code = "\n<script src=\"{$scriptSrc}\"></script>\n";
                $code .= "<script>\n";
                $code .= "unreadPosts.postKey = {$postKeyJs};\n";
                $code .= "unreadPosts.rootUrl = {$rootUrlJs};\n";
                if ($enableAjax) {
                    $code .= "unreadPosts.interval = {$interval};\n";
                    $code .= "unreadPosts.enable = true;\n";
                    $code .= "unreadPosts.fid = {$fidJs};\n";
                    $code .= "unreadPosts.start();\n";
                }
                $code .= "</script>";
            }
            $content = str_replace('<!-- UNREADPOSTS_JS -->', $code, $content);
        }

        // Mark all threads read link in search results
        if (strpos($content, '<!-- UNREADPOSTS_MARKALL -->') !== false) {
            $mark_link = '';
            if (self::getConfig('MarkAllReadLink')
                && defined('THIS_SCRIPT')
                && THIS_SCRIPT === 'search.php'
                && ((int)$postcount > 0 || (int)$threadcount > 0)) {
                $post_code_string = "&amp;my_post_key={$mybb->post_code}";
                eval("\$mark_link = \"" . $templates->get("unreadPosts_markAllReadLink") . "\";");
            }
            $content = str_replace('<!-- UNREADPOSTS_MARKALL -->', $mark_link, $content);
        }

        // Unread link and counter (skip SQL query entirely if placeholder is absent)
        if (strpos($content, '<!-- UNREADPOSTS_LINK -->') !== false) {
            $unreadPosts = self::renderUnreadLink(true);
            $content = str_replace('<!-- UNREADPOSTS_LINK -->', $unreadPosts, $content);
        }

        return $content;
    }


    /**
     * Get actual thread read plugin data
     *
     */
    public static function getReadTime($tid = 0, $fid = 0)
    {
        global $db, $lang, $mybb, $thread;

        if (!empty(self::$readTime)) {
            return self::$readTime;
        }

        $tid = (int)$tid ?: (!empty($thread['tid']) ? (int)$thread['tid'] : 0);
        $globalFid = isset($GLOBALS['fid']) ? (int)$GLOBALS['fid'] : 0;
        $fid = (int)$fid ?: (!empty($thread['fid']) ? (int)$thread['fid'] : $globalFid);

        if (!$tid || !$fid) {
            return self::getEffectiveLastmark();
        }

        // Load lang file to showthread
        $lang->load('unreadPosts');

        $uid = self::getUserValue('uid');

        $result = $db->simple_select(
            'threadsread',
            'dateline',
            "uid='{$uid}' AND tid='{$tid}'"
        );
        $row = $db->fetch_array($result);
        self::$hadThreadRead = !empty($row);
        self::$threadReadTime = empty($row['dateline']) ? 0 : (int)$row['dateline'];

        $parentFids = [];
        if (!empty($mybb->settings['readparentforums']) && function_exists('get_parent_list')) {
            $parentList = get_parent_list($fid);
            if (!empty($parentList)) {
                foreach (explode(',', $parentList) as $pfid) {
                    $pfid = (int)$pfid;
                    if ($pfid > 0 && $pfid !== $fid) {
                        $parentFids[$pfid] = $pfid;
                    }
                }
            }
        }

        $allFids = array_merge([$fid], array_values($parentFids));
        $fidIn = implode(',', array_map('intval', array_unique($allFids)));

        self::$hadForumRead = false;
        self::$forumReadTime = 0;
        self::$parentForumReads = [];
        foreach ($parentFids as $pfid) {
            self::$parentForumReads[$pfid] = ['had' => false, 'dateline' => 0];
        }

        $result = $db->simple_select(
            'forumsread',
            'fid, dateline',
            "uid='{$uid}' AND fid IN ({$fidIn})"
        );
        while ($row = $db->fetch_array($result)) {
            $rowFid = (int)$row['fid'];
            $dateline = empty($row['dateline']) ? 0 : (int)$row['dateline'];
            if ($rowFid === $fid) {
                self::$hadForumRead = true;
                self::$forumReadTime = $dateline;
            } elseif (isset(self::$parentForumReads[$rowFid])) {
                self::$parentForumReads[$rowFid] = ['had' => true, 'dateline' => $dateline];
            }
        }

        self::$readTime = max(self::$threadReadTime, self::$forumReadTime, self::getEffectiveLastmark());
        return self::$readTime;
    }


    /**
     * Render unread link/counter template with optional FidMode URL filtering
     *
     */
    private static function renderUnreadLink($allowCounter)
    {
        global $lang, $mybb, $templates;

        $showCounter = $allowCounter && (bool)self::getConfig('StatusCounter') && self::isPageCounterAllowed();
        $unreadPosts = '';
        $unreadPostsCounter = '';

        if (!$showCounter) {
            eval("\$unreadPosts = \"" . $templates->get("unreadPosts_link") . "\";");
        } else {
            $numUnreads = self::countUnreadPosts();
            if (self::getConfig('StatusCounterHide') && $numUnreads === 0) {
                eval("\$unreadPosts = \"" . $templates->get("unreadPosts_noData") . "\";");
            } else {
                if ($numUnreads > self::$limit) {
                    $numUnreads = self::$limit . '+';
                }
                eval("\$unreadPostsCounter = \"" . $templates->get("unreadPosts_counter") . "\";");
                eval("\$unreadPosts = \"" . $templates->get("unreadPosts_linkCounter") . "\";");
            }
        }

        if (self::getConfig('FidMode') && self::$fid > 0) {
            $unreadPosts = str_replace('?action=unreads', '?action=unreads&amp;fid=' . (int)self::$fid, $unreadPosts);
        }

        return $unreadPosts;
    }


    /**
     * Count unread posts up to configured limit + 1
     *
     * @return int
     */
    private static function countUnreadPosts()
    {
        global $db;

        $where = self::buildSQLWhere();
        $limit = self::buildSQLLimit();
        $uid = self::getUserValue('uid');

        $sql = "SELECT COUNT(*) AS unread_count
                FROM (
                    SELECT 1
                    FROM " . TABLE_PREFIX . "threads t
                    INNER JOIN " . TABLE_PREFIX . "posts p ON (p.tid = t.tid)
                    LEFT JOIN " . TABLE_PREFIX . "threadsread tr ON (tr.uid = {$uid} AND t.tid = tr.tid)
                    LEFT JOIN " . TABLE_PREFIX . "forumsread fr ON (fr.uid = {$uid} AND t.fid = fr.fid)
                    WHERE {$where}
                      AND p.visible = 1
                      AND " . self::getUnreadDatelineWhere('t.lastpost') . "
                      AND " . self::getUnreadDatelineWhere('p.dateline') . "
                    LIMIT {$limit}
                ) AS unread_posts_subquery";
        $result = $db->query($sql);

        return (int)$db->fetch_field($result, 'unread_count');
    }


    /**
     * Count unread threads within a single forum using plugin lastmark rules
     *
     * @param int $fid
     * @return int
     */
    private static function fetchForumUnreadCount($fid)
    {
        global $db;

        $fid = (int)$fid;
        $uid = self::getUserValue('uid');
        if ($fid <= 0 || $uid <= 0) {
            return 0;
        }

        $onlyview = '';
        $permissions = forum_permissions($fid);
        if (!empty($permissions['canonlyviewownthreads'])) {
            $onlyview = " AND t.uid = '{$uid}'";
        }

        $sql = "SELECT COUNT(t.tid) AS unread_count
                FROM " . TABLE_PREFIX . "threads t
                LEFT JOIN " . TABLE_PREFIX . "threadsread tr ON (tr.tid = t.tid AND tr.uid = '{$uid}')
                LEFT JOIN " . TABLE_PREFIX . "forumsread fr ON (fr.fid = t.fid AND fr.uid = '{$uid}')
                WHERE t.visible = 1
                  AND t.closed NOT LIKE 'moved|%'
                  AND t.fid = '{$fid}'
                  AND " . self::getUnreadDatelineWhere('t.lastpost') . $onlyview;
        $result = $db->query($sql);

        return (int)$db->fetch_field($result, 'unread_count');
    }


    /**
     * Helper function to decide if unread counter is allowed on current page
     *
     * @return bool Is allowed or not allowed
     */
    private static function isPageCounterAllowed()
    {
        if (defined('THIS_SCRIPT') && THIS_SCRIPT === 'xmlhttp.php') {
            return true;
        }

        $allowedPages = array_filter(
            array_map('trim', explode("\n", (string)self::getConfig('CounterPages'))),
            static function ($page) {
                return $page !== '';
            }
        );

        if (empty($allowedPages)) {
            return true;
        }

        return defined('THIS_SCRIPT') && in_array(THIS_SCRIPT, $allowedPages, true);
    }


    /**
     * Prepare WHERE statement for unread posts search query
     *
     * @return string
     */
    private static function buildSQLWhere()
    {
        if (self::$where !== '') {
            return self::$where;
        }

        // Standard where
        $where = 't.visible = 1';

        // Exclude moved thread redirects if enabled
        if (self::getConfig('StatusMoved')) {
            $where .= " AND t.closed NOT LIKE 'moved|%'";
        }

        // Only one fid forum
        if (self::$fid > 0) {
            $where .= " AND t.fid = '" . (int)self::$fid . "'";
        }

        $exceptions = self::getConfig('Exceptions');
        if (!empty($exceptions)) {
            // All forums?
            if ($exceptions == '-1') {
                self::$where = $where . ' AND 1 = 0';
                return self::$where;
            }

            $exceptions = implode(',', array_filter(array_map('intval', explode(',', $exceptions))));
            if ($exceptions !== '') {
                $where .= ' AND t.fid NOT IN (' . $exceptions . ')';
            }
        }

        // Permissions
        $onlyusfids = [];

        // Check group permissions if we can't view threads not started by us
        $group_permissions = forum_permissions();
        if (is_array($group_permissions)) {
            foreach ($group_permissions as $fid => $forum_permissions) {
                if (!empty($forum_permissions['canonlyviewownthreads'])) {
                    $onlyusfids[] = (int)$fid;
                }
            }
        }
        if (!empty($onlyusfids)) {
            $onlyUsList = implode(',', $onlyusfids);
            $where .= " AND ((t.fid IN({$onlyUsList}) AND t.uid='" . self::getUserValue('uid') . "') OR t.fid NOT IN({$onlyUsList}))";
        }

        // Unsearchable forums
        if (!function_exists('get_unsearchable_forums')) {
            require_once MYBB_ROOT . 'inc/functions_search.php';
        }

        global $unsearchableforums;
        $unsearchableforums = '';

        $unsearchforums = get_unsearchable_forums();
        if ($unsearchforums) {
            $where .= " AND t.fid NOT IN ($unsearchforums)";
        }

        // Inactive forums
        $inactiveforums = get_inactive_forums();
        if ($inactiveforums) {
            $where .= " AND t.fid NOT IN ($inactiveforums)";
        }

        self::$where = $where;
        return self::$where;
    }


    /**
     * Prepare LIMIT for search query
     *
     */
    private static function buildSQLLimit()
    {
        if (!self::getConfig('StatusCounter')) {
            self::$limit = 1;
            return 1;
        }

        $limit = (int)self::getConfig('Limit');
        if ($limit <= 0 || $limit > 10000) {
            $limit = 500;
        }

        self::$limit = $limit;
        return $limit + 1;
    }


    /**
     * Helper function to get variable from config
     *
     * @param string $name Name of config to get
     * @return string Data config from MyBB Settings
     */
    public static function getConfig($name)
    {
        global $mybb;

        $setting = "unreadPosts{$name}";
        if (isset($mybb->settings[$setting])) {
            return $mybb->settings[$setting];
        }

        return isset(self::$defaults[$name]) ? self::$defaults[$name] : '';
    }


    /**
     * Show ACP notices when legacy core patch or disabled threadreadcut is detected.
     *
     */
    public static function showLegacyCorePatchNotice()
    {
        global $lang, $mybb, $page;

        if (!isset($page->extra_messages) || !is_array($page->extra_messages)) {
            $page->extra_messages = [];
        }

        $indicatorsFile = MYBB_ROOT . 'inc/functions_indicators.php';
        if (is_readable($indicatorsFile) && strpos((string)file_get_contents($indicatorsFile), 'Unread posts MOD') !== false) {
            $lang->load('unreadPosts');
            $page->extra_messages[] = [
                'message' => $lang->unreadPostsLegacyCorePatchWarning,
                'type' => 'error',
            ];
        }

        if (unreadPosts_is_installed() && (int)($mybb->settings['threadreadcut'] ?? 0) <= 0) {
            $lang->load('unreadPosts');
            $page->extra_messages[] = [
                'message' => $lang->unreadPostsThreadReadCutWarning,
                'type' => 'error',
            ];
        }
    }


    /**
     * Store read state without relying on a modified MyBB core function signature.
     *
     */
    private static function markThreadRead($tid, $fid, $markTime = 0, $markForumWhenClear = false)
    {
        global $db, $mybb;

        $tid = (int)$tid;
        $fid = (int)$fid;
        $uid = self::getUserValue('uid');
        $markTime = (int)$markTime;

        if (!$tid || !$fid || !$uid || !$markTime || empty($mybb->settings['threadreadcut'])) {
            return;
        }

        switch ($db->type) {
            case 'pgsql':
            case 'sqlite':
                $db->replace_query('threadsread', ['tid' => $tid, 'uid' => $uid, 'dateline' => $markTime], ['tid', 'uid']);
                break;
            default:
                $db->write_query("
                    REPLACE INTO " . TABLE_PREFIX . "threadsread (tid, uid, dateline)
                    VALUES('{$tid}', '{$uid}', '{$markTime}')
                ");
        }

        if ($markForumWhenClear && self::fetchForumUnreadCount($fid) === 0) {
            require_once MYBB_ROOT . 'inc/functions_indicators.php';
            mark_forum_read($fid);
        }
    }


    /**
     * Revert an over-eager forum (and parent forum) read timestamp after viewing only part of a thread.
     *
     */
    public static function restoreForumReadTime($fid)
    {
        global $db;

        $fid = (int)$fid;
        $uid = self::getUserValue('uid');
        if (!$fid || !$uid) {
            return;
        }

        $targets = [$fid => ['had' => self::$hadForumRead, 'dateline' => self::$forumReadTime]] + self::$parentForumReads;
        foreach ($targets as $targetFid => $state) {
            $targetFid = (int)$targetFid;
            if (!$targetFid) {
                continue;
            }

            if (!empty($state['had']) && !empty($state['dateline']) && (int)$state['dateline'] > 0) {
                $dateline = (int)$state['dateline'];
                switch ($db->type) {
                    case 'pgsql':
                    case 'sqlite':
                        $db->replace_query(
                            'forumsread',
                            ['fid' => $targetFid, 'uid' => $uid, 'dateline' => $dateline],
                            ['fid', 'uid']
                        );
                        break;
                    default:
                        $db->write_query("
                            REPLACE INTO " . TABLE_PREFIX . "forumsread (fid, uid, dateline)
                            VALUES('{$targetFid}', '{$uid}', '{$dateline}')
                        ");
                }
            } else {
                $db->delete_query('forumsread', "fid = '{$targetFid}' AND uid = '{$uid}'");
            }
        }
    }


    /**
     * Compute effective lastmark clamped by threadreadcut and falling back to regdate.
     *
     * @return int
     */
    private static function getEffectiveLastmark()
    {
        global $mybb;

        $lastmark = self::getUserValue('lastmark');
        if ($lastmark <= 0) {
            $lastmark = self::getUserValue('regdate');
        }

        if (!empty($mybb->settings['threadreadcut']) && (int)$mybb->settings['threadreadcut'] > 0) {
            $cutoff = TIME_NOW - ((int)$mybb->settings['threadreadcut'] * 86400);
            $lastmark = max($lastmark, $cutoff);
        }

        return (int)$lastmark;
    }


    /**
     * Build DB-specific unread timestamp conditions.
     *
     */
    private static function getUnreadDatelineWhere($datelineExpression)
    {
        $lastmark = self::getEffectiveLastmark();

        return "{$datelineExpression} > " . self::ifNull('tr.dateline', $lastmark) . "
                  AND {$datelineExpression} > " . self::ifNull('fr.dateline', $lastmark) . "
                  AND {$datelineExpression} > {$lastmark}";
    }


    /**
     * DB-specific null fallback expression.
     *
     */
    private static function ifNull($expression, $fallback)
    {
        global $db;

        $fallback = (int)$fallback;
        if ($db->type === 'pgsql' || $db->type === 'sqlite') {
            return "COALESCE({$expression},{$fallback})";
        }

        return "IFNULL({$expression},{$fallback})";
    }


    /**
     * Use MyBB's packed session IP when available.
     *
     */
    private static function getPackedIpAddress()
    {
        global $db, $session;

        if (!empty($session->packedip)) {
            return $db->escape_binary($session->packedip);
        }

        return $db->escape_binary(my_inet_pton($session->ipaddress));
    }


    /**
     * Read request input with MyBB defaults.
     *
     */
    private static function getInput($name, $type = MyBB::INPUT_STRING)
    {
        global $mybb;

        return $mybb->get_input($name, $type);
    }


    /**
     * Read current user fields without PHP 8 undefined-index warnings.
     *
     */
    private static function getUserValue($name, $default = 0)
    {
        global $mybb;

        return isset($mybb->user[$name]) ? (int)$mybb->user[$name] : (int)$default;
    }

}
