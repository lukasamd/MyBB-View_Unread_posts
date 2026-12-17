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
if (!defined("IN_MYBB")) exit;

/**
 * Plugin Installator Class
 *
 */
class unreadPostsInstaller
{

    public static function install()
    {
        global $db, $lang;

        $lang->load('unreadPosts');
        self::removeSettings();

        $result = $db->simple_select('settinggroups', 'MAX(disporder) AS max_disporder');
        $max_disporder = (int)$db->fetch_field($result, 'max_disporder');
        $disporder = 1;

        $settings_group = array(
            'name' => 'unreadPosts',
            'title' => $db->escape_string($lang->unreadPostsName),
            'description' => $db->escape_string($lang->unreadPostsGroupDesc),
            'disporder' => $max_disporder + 1,
            'isdefault' => '0'
        );
        $db->insert_query('settinggroups', $settings_group);
        $gid = (int)$db->insert_id();

        $setting = array(
            'name' => 'unreadPostsExceptions',
            'title' => $db->escape_string($lang->unreadPostsExceptions),
            'description' => $db->escape_string($lang->unreadPostsExceptionsDesc),
            'optionscode' => 'forumselect',
            'value' => '',
            'disporder' => $disporder++,
            'gid' => $gid
        );
        $db->insert_query('settings', $setting);

        $setting = array(
            'name' => 'unreadPostsStatusActionUnread',
            'title' => $db->escape_string($lang->unreadPostsStatusActionUnread),
            'description' => $db->escape_string($lang->unreadPostsStatusActionUnreadDesc),
            'optionscode' => 'onoff',
            'value' => '1',
            'disporder' => $disporder++,
            'gid' => $gid
        );
        $db->insert_query('settings', $setting);

        $setting = array(
            'name' => 'unreadPostsStatusPostbitMark',
            'title' => $db->escape_string($lang->unreadPostsStatusPostbitMark),
            'description' => $db->escape_string($lang->unreadPostsStatusPostbitMarkDesc),
            'optionscode' => 'onoff',
            'value' => '1',
            'disporder' => $disporder++,
            'gid' => $gid
        );
        $db->insert_query('settings', $setting);

        $setting = array(
            'name' => 'unreadPostsStatusCounter',
            'title' => $db->escape_string($lang->unreadPostsStatusCounter),
            'description' => $db->escape_string($lang->unreadPostsStatusCounterDesc),
            'optionscode' => 'onoff',
            'value' => '1',
            'disporder' => $disporder++,
            'gid' => $gid
        );
        $db->insert_query('settings', $setting);

        $setting = array(
            'name' => 'unreadPostsCounterRefresh',
            'title' => $db->escape_string($lang->unreadPostsCounterRefresh),
            'description' => $db->escape_string($lang->unreadPostsCounterRefreshDesc),
            'optionscode' => 'onoff',
            'value' => '1',
            'disporder' => $disporder++,
            'gid' => $gid
        );
        $db->insert_query('settings', $setting);

        $setting = array(
            'name' => 'unreadPostsCounterRefreshInterval',
            'title' => $db->escape_string($lang->unreadPostsCounterRefreshInterval),
            'description' => $db->escape_string($lang->unreadPostsCounterRefreshIntervalDesc),
            'optionscode' => 'numeric',
            'value' => '30',
            'disporder' => $disporder++,
            'gid' => $gid
        );
        $db->insert_query('settings', $setting);

        $setting = array(
            'name' => 'unreadPostsLimit',
            'title' => $db->escape_string($lang->unreadPostsLimit),
            'description' => $db->escape_string($lang->unreadPostsLimitDesc),
            'optionscode' => 'numeric',
            'value' => '500',
            'disporder' => $disporder++,
            'gid' => $gid
        );
        $db->insert_query('settings', $setting);

        $setting = array(
            'name' => 'unreadPostsStatusMoved',
            'title' => $db->escape_string($lang->unreadPostsStatusMoved),
            'description' => $db->escape_string($lang->unreadPostsStatusMovedDesc),
            'optionscode' => 'onoff',
            'value' => '0',
            'disporder' => $disporder++,
            'gid' => $gid
        );
        $db->insert_query('settings', $setting);

        $setting = array(
            'name' => 'unreadPostsStatusCounterHide',
            'title' => $db->escape_string($lang->unreadPostsStatusCounterHide),
            'description' => $db->escape_string($lang->unreadPostsStatusCounterHideDesc),
            'optionscode' => 'onoff',
            'value' => '0',
            'disporder' => $disporder++,
            'gid' => $gid
        );
        $db->insert_query('settings', $setting);

        $setting = array(
            'name' => 'unreadPostsCounterPages',
            'title' => $db->escape_string($lang->unreadPostsCounterPages),
            'description' => $db->escape_string($lang->unreadPostsCounterPagesDesc),
            'optionscode' => 'textarea',
            'value' => 'index.php',
            'disporder' => $disporder++,
            'gid' => $gid
        );
        $db->insert_query('settings', $setting);

        $setting = array(
            'name' => 'unreadPostsMarkAllReadLink',
            'title' => $db->escape_string($lang->unreadPostsMarkAllReadLink),
            'description' => $db->escape_string($lang->unreadPostsMarkAllReadLinkDesc),
            'optionscode' => 'onoff',
            'value' => '1',
            'disporder' => $disporder++,
            'gid' => $gid
        );
        $db->insert_query('settings', $setting);

        $setting = array(
            'name' => 'unreadPostsThreadStartDate',
            'title' => $db->escape_string($lang->unreadPostsThreadStartDate),
            'description' => $db->escape_string($lang->unreadPostsThreadStartDateDesc),
            'optionscode' => 'onoff',
            'value' => "1",
            'disporder' => $disporder++,
            'gid' => $gid
        );
        $db->insert_query('settings', $setting);

        $setting = array(
            'name' => 'unreadPostsFidMode',
            'title' => $db->escape_string($lang->unreadPostsFidMode),
            'description' => $db->escape_string($lang->unreadPostsFidModeDesc),
            'optionscode' => 'onoff',
            'value' => "0",
            'disporder' => $disporder++,
            'gid' => $gid
        );
        $db->insert_query('settings', $setting);

        // Add lastmark field - time when user marked all forums read
        $columnDef = ($db->type === 'pgsql' || $db->type === 'sqlite')
            ? "INT NOT NULL DEFAULT '0'"
            : "INT UNSIGNED NOT NULL DEFAULT '0'";

        if (!$db->field_exists('lastmark', 'users')) {
            $db->add_column('users', 'lastmark', $columnDef);
        }

        // Initialize only uninitialized users using their most recent visit or registration timestamp
        $db->update_query(
            'users',
            array('lastmark' => 'CASE WHEN lastvisit > regdate THEN lastvisit ELSE regdate END'),
            "lastmark = '0'",
            '',
            true
        );

        rebuild_settings();
    }


    private static function removeSettings()
    {
        global $db;

        $result = $db->simple_select('settinggroups', 'gid', "name = 'unreadPosts'");
        $gid = (int)$db->fetch_field($result, 'gid');

        if ($gid > 0) {
            $db->delete_query('settings', "gid = '{$gid}'");
            $db->delete_query('settinggroups', "gid = '{$gid}'");
        }

        $db->delete_query('settings', "name LIKE 'unreadPosts%'");
    }


    public static function uninstall()
    {
        global $db;

        self::removeSettings();

        if ($db->field_exists('lastmark', 'users')) {
            $db->drop_column('users', 'lastmark');
        }

        rebuild_settings();
    }

}
