/**
 * Asyntai Chatbot admin screen.
 *
 * @category  Asyntai
 * @package   AsyntaiSyliusChatbotPlugin
 * @author    Asyntai <hello@asyntai.com>
 * @copyright Copyright (c) Asyntai
 * @license   MIT License
 */

(function () {
    'use strict';

    var POLL_MS = 2000;
    var MAX_POLLS = 300;

    function start() {
        var box = document.getElementById('asyntai-settings-wrap');
        if (!box) {
            return;
        }
        var d = box.dataset;

        function call(url, body) {
            return fetch(url, {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json', 'X-Asyntai-Csrf': d.csrf },
                body: JSON.stringify(body || {})
            }).then(function (r) { return r.json(); });
        }

        function say(text, ok) {
            var el = document.getElementById('asyntai-alert');
            if (!el) {
                return;
            }
            el.style.display = text ? 'block' : 'none';
            el.className = 'alert ' + (ok ? 'alert-success' : 'alert-danger');
            el.textContent = text || '';
        }

        var button = document.getElementById('asyntai-connect-btn');

        function poll(state, popup, count) {
            if (count >= MAX_POLLS) {
                say('The sign-in took too long. Please try again.', false);
                button.disabled = false;
                return;
            }
            call(d.poll, { state: state }).then(function (answer) {
                if (answer && answer.ready) {
                    say('Connected. The chatbot is now on your shop.', true);
                    if (popup && !popup.closed) {
                        popup.close();
                    }
                    window.location.reload();
                    return;
                }
                if (answer && answer.ok === false) {
                    say(answer.error === 'expired' ? 'The sign-in took too long. Please try again.' : 'The connection could not be made. Please try again.', false);
                    button.disabled = false;
                    return;
                }
                window.setTimeout(function () { poll(state, popup, count + 1); }, POLL_MS);
            }).catch(function () {
                window.setTimeout(function () { poll(state, popup, count + 1); }, POLL_MS);
            });
        }

        if (button) {
            button.addEventListener('click', function () {
                // Opened inside the click so the browser does not block it.
                var popup = window.open('', 'asyntai_connect', 'width=800,height=720,scrollbars=yes,resizable=yes');
                if (!popup) {
                    say('Your browser blocked the sign-in window. Allow pop-ups for this site and try again.', false);
                    return;
                }
                button.disabled = true;
                say('Finish the sign-in in the new window...', true);
                call(d.prepare).then(function (answer) {
                    if (!answer || !answer.ok || !answer.url) {
                        popup.close();
                        say('The connection could not be made. Check that this server can make outgoing HTTPS requests, then try again.', false);
                        button.disabled = false;
                        return;
                    }
                    popup.location.href = answer.url;
                    poll(answer.state, popup, 0);
                }).catch(function () {
                    popup.close();
                    say('The connection could not be made. Please try again.', false);
                    button.disabled = false;
                });
            });
        }

        var save = document.getElementById('asyntai-share-save');
        if (save) {
            save.addEventListener('click', function () {
                var share = document.getElementById('asyntai-share');
                var channel = document.getElementById('asyntai-channel');
                call(d.share, { enabled: !!(share && share.checked), channel: channel ? channel.value : '' }).then(function (answer) {
                    if (answer && answer.needs_connect) {
                        say('Saved. Click "Connect again" once, so the chatbot can start reading your products.', true);
                    } else if (answer && answer.ok) {
                        say('Saved.', true);
                    } else {
                        say('Could not save. Please reload the page and try again.', false);
                    }
                });
            });
        }

        var reset = document.getElementById('asyntai-reset');
        if (reset) {
            reset.addEventListener('click', function () {
                if (!window.confirm('Disconnect the shop from Asyntai?')) {
                    return;
                }
                call(d.reset).then(function () { window.location.reload(); });
            });
        }

        var sync = document.getElementById('asyntai-sync');
        if (sync && d.connected === '1') {
            call(d.status).then(function (answer) {
                var s = answer && answer.sync;
                if (!s) {
                    return;
                }
                if (s.status === 'completed') {
                    sync.textContent = 'Shared with the chatbot: ' + s.count + ' items (products and shop information).';
                } else if (s.status === 'error' || s.status === 'failed') {
                    sync.textContent = 'Asyntai could not read your products. Click "Connect again" to fix it.';
                } else {
                    sync.textContent = 'Asyntai is reading your products...';
                }
            }).catch(function () {});
        }
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', start);
    } else {
        start();
    }
})();
