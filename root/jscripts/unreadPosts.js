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

(function($) {
    var unreadPosts = {

        timeout:         false,
        interval:        30,
        enable:          false,
        fid:             0,
        hide:            false,
        postKey:         '',
        rootUrl:         '',
        started:         false,
        lastPollAt:      0,
        requestInFlight: false,

        getXmlhttpUrl: function() {
            return (unreadPosts.rootUrl ? unreadPosts.rootUrl.replace(/\/+$/, '') + '/' : '') + 'xmlhttp.php';
        },

        getIntervalMs: function() {
            return Math.max(5, parseInt(unreadPosts.interval, 10) || 30) * 1000;
        },

        scheduleNext: function() {
            if (unreadPosts.timeout) {
                clearTimeout(unreadPosts.timeout);
                unreadPosts.timeout = false;
            }
            if (!unreadPosts.enable) {
                return;
            }
            unreadPosts.timeout = setTimeout(unreadPosts.updateCounter, unreadPosts.getIntervalMs());
        },

        start: function() {
            if (!unreadPosts.enable) {
                return;
            }

            if (!unreadPosts.lastPollAt) {
                unreadPosts.lastPollAt = Date.now();
            }

            if (!unreadPosts.started) {
                unreadPosts.started = true;
                if (typeof document !== 'undefined' && document.addEventListener) {
                    document.addEventListener('visibilitychange', function() {
                        if (!document.hidden && unreadPosts.enable && (Date.now() - unreadPosts.lastPollAt) >= unreadPosts.getIntervalMs()) {
                            unreadPosts.updateCounter();
                        }
                    });
                }
            }

            unreadPosts.scheduleNext();
        },

        updateCounter: function() {
            if (!unreadPosts.enable) {
                return;
            }

            if (typeof document !== 'undefined' && document.hidden) {
                unreadPosts.scheduleNext();
                return;
            }

            if (unreadPosts.requestInFlight) {
                return;
            }

            unreadPosts.requestInFlight = true;
            unreadPosts.lastPollAt = Date.now();

            $.ajax({
                type: 'GET',
                url: unreadPosts.getXmlhttpUrl(),
                data: {
                    action: 'unreadPosts_getUnreads',
                    fid: unreadPosts.fid
                },
                dataType: 'html'
            }).done(function(data) {
                if (typeof data === 'string' && data.indexOf('id="unreadCounter"') !== -1) {
                    $('#unreadCounter').replaceWith(data);
                }
            }).always(function() {
                unreadPosts.requestInFlight = false;
                unreadPosts.scheduleNext();
            });
        }
    };

    window.unreadPosts = unreadPosts;

    $(document).ready(function() {
        $(document).on('click', '.thread_unread', function() {
            var element = $(this);
            var tid = element.attr('id');

            if (!tid || element.data('unreadMarking')) {
                return;
            }

            tid = tid.replace('thread', '');
            element.data('unreadMarking', true);

            $.ajax({
                type: 'POST',
                url: unreadPosts.getXmlhttpUrl(),
                dataType: 'json',
                data: {
                    tid: tid,
                    action: 'unreadPosts_markThread',
                    my_post_key: unreadPosts.postKey
                },
                success: function(response) {
                    if (!response || response.ok !== true) {
                        return;
                    }

                    element.removeClass('thread_unread');
                    element.attr('class', function(i, cls) {
                        return (cls || '').replace(/\b(dot_)?new([a-z_]*folder)\b/g, '$1$2');
                    });
                    element.closest('tr').find('a.subject_new').removeClass('subject_new').addClass('subject_old');
                },
                complete: function() {
                    element.data('unreadMarking', false);
                }
            });
        });
    });
})(jQuery);
