/**
 * Convergent Dashboard Server - FreePBX Module
 * JavaScript
 */

(function($) {
    'use strict';

    // FreePBX loads module pages both as a full page and via its admin
    // framework's dynamic loader, causing this script to execute twice.
    // Exit immediately on the second run so no handlers are doubled.
    if (window._convergentLoaded) {
        return;
    }
    window._convergentLoaded = true;

    // Module namespace
    var Convergent = {
        // Store detected credentials for copy-to-settings functionality
        detectedCredentials: null,

        // In-flight service action tracker — prevents duplicate concurrent requests
        // (FreePBX can surface two click paths for one button press)
        _pendingActions: {},

        // Initialize the module
        init: function() {
            var self = this;

            // Track which tab is active (from query param on load)
            var params = new URLSearchParams(window.location.search);
            this.currentTab = params.get('tab') || 'status';

            // Update on tab switch
            $('a[data-toggle="tab"]').on('shown.bs.tab', function(e) {
                self.currentTab = $(e.target).attr('href').replace('#', '');
            });

            this.bindEvents();
            this.initPasswordToggles();
            this.initStatusSections();
        },

        // Track the current tab (updated on tab switch)
        currentTab: 'status',

        // Reload the page while preserving the active tab via ?tab= query param
        reloadPage: function() {
            var params = new URLSearchParams(window.location.search);
            params.delete('tab');
            if (this.currentTab && this.currentTab !== 'status') {
                params.set('tab', this.currentTab);
            }
            window.location.href = window.location.pathname + '?' + params.toString();
        },

        // Bind event handlers
        bindEvents: function() {
            var self = this;

            // Use a namespace (.cvg) on all handlers so .off() removes any
            // previously registered copies before re-adding. FreePBX loads
            // module pages both as a full page and via its admin framework,
            // causing this function to run twice and duplicate delegated
            // handlers — the namespace prevents that from stacking.

            // Service action buttons
            $(document).off('click.cvg-service', '.btn-service-action')
                       .on('click.cvg-service', '.btn-service-action', function() {
                var action = $(this).data('action');
                self.serviceAction(action);
            });

            // Auto-detect buttons in settings tab (per-section)
            $(document).off('click.cvg-detect', '.btn-auto-detect')
                       .on('click.cvg-detect', '.btn-auto-detect', function() {
                var type = $(this).data('type');
                self.autoDetectCredentials(type);
            });

            // Copy to settings buttons (from credentials tab)
            $(document).off('click.cvg-copy', '.btn-copy-to-settings')
                       .on('click.cvg-copy', '.btn-copy-to-settings', function() {
                var type = $(this).data('type');
                self.copyToSettings(type);
            });

            // Buttons inside the Status tab's lazily-loaded panels: those panels
            // are replaced over AJAX after this runs, so delegate from document.
            $(document).off('click.cvg-refresh-status', '#btn-refresh-status')
                       .on('click.cvg-refresh-status', '#btn-refresh-status', function() {
                self.refreshStatus();
            });
            $(document).off('click.cvg-setup', '#btn-setup-service')
                       .on('click.cvg-setup', '#btn-setup-service', function() {
                self.setupService();
            });
            $(document).off('click.cvg-update-certs', '#btn-update-certificates')
                       .on('click.cvg-update-certs', '#btn-update-certificates', function() {
                self.updateCertificates();
            });
            $(document).off('click.cvg-refresh-cert', '#btn-refresh-cert-info')
                       .on('click.cvg-refresh-cert', '#btn-refresh-cert-info', function() {
                self.loadStatusSection('cert');
            });
            $(document).off('click.cvg-retry', '.btn-cvg-section-retry')
                       .on('click.cvg-retry', '.btn-cvg-section-retry', function() {
                self.loadStatusSection($(this).data('section'), true);
            });

            // Direct element handlers — .off().on() also deduplicates these
            $('#btn-check-update').off('click.cvg').on('click.cvg', function() {
                self.checkForUpdates();
            });
            $('#btn-test-connection').off('click.cvg').on('click.cvg', function() {
                self.testConnection();
            });
            $('#btn-refresh-credentials').off('click.cvg').on('click.cvg', function() {
                self.reloadPage();
            });
            $('#btn-save-and-restart').off('click.cvg').on('click.cvg', function() {
                self.saveAndRestart();
            });
            $('#btn-auto-detect-all').off('click.cvg').on('click.cvg', function() {
                self.autoDetectAllCredentials();
            });
            $('#btn-copy-all-to-settings').off('click.cvg').on('click.cvg', function() {
                self.copyAllToSettings();
            });
            $('#btn-check-module-update').off('click.cvg').on('click.cvg', function() {
                self.checkModuleUpdate();
            });
            $('#btn-force-reinstall-module').off('click.cvg').on('click.cvg', function() {
                self.forceReinstallModule();
            });
            self.initFaxTrunks();
        },

        // Outbound Fax Trunks: order is the order of the rows (ticked boxes post
        // in document order). Drag (jQuery UI, when FreePBX has it) or arrows.
        initFaxTrunks: function() {
            var $list = $('.cvg-fax-trunk-list');
            if (!$list.length) return;
            var suffix = function(k) {
                if (k % 100 >= 11 && k % 100 <= 13) return 'th';
                return ['th', 'st', 'nd', 'rd'][k % 10] || 'th';
            };
            var renumber = function() {
                var n = 0;
                $list.children('.cvg-fax-trunk').each(function() {
                    var on = $(this).find('input[type=checkbox]').prop('checked');
                    $(this).find('.cvg-fax-trunk-rank').text(on ? (++n) + suffix(n) : '');
                });
            };
            $list.off('.cvg').on('click.cvg', '.cvg-fax-trunk-up', function() {
                var $li = $(this).closest('li');
                $li.prev().before($li);
                renumber();
            }).on('click.cvg', '.cvg-fax-trunk-down', function() {
                var $li = $(this).closest('li');
                $li.next().after($li);
                renumber();
            }).on('change.cvg', 'input[type=checkbox]', renumber);
            if ($.fn.sortable) {
                $list.sortable({ items: '> li', axis: 'y', update: renumber });
            }
            renumber();
        },

        // In-flight status_section requests, by section name
        _sectionRequests: {},

        // Load the Status tab's slow panels the first time that tab is shown
        // (straight away if the page opened on it). Loading them only when
        // needed keeps other tabs from paying for PM2/Node checks.
        initStatusSections: function() {
            var self = this;
            if (!$('.cvg-status-section').length) {
                return;
            }
            if ($('#status').hasClass('active')) {
                this.loadStatusSections(false);
                return;
            }
            $('a[href="#status"]').one('shown.bs.tab', function() {
                self.loadStatusSections(false);
            });
        },

        // Request every Status-tab panel in parallel; each one renders as soon
        // as its own response arrives.
        loadStatusSections: function(fresh) {
            var self = this;
            $('.cvg-status-section').each(function() {
                self.loadStatusSection($(this).data('section'), fresh);
            });
        },

        // Fetch one server-rendered Status-tab panel and swap it in.
        // fresh: bypass the server's short-lived Node.js detection cache.
        loadStatusSection: function(section, fresh) {
            var self = this;
            var $container = $('.cvg-status-section[data-section="' + section + '"]');
            if (!$container.length) {
                return;
            }

            // A newer request for the same section supersedes an older one
            if (this._sectionRequests[section]) {
                this._sectionRequests[section].abort();
            }
            $container.addClass('cvg-section-refreshing');

            var xhr = $.ajax({
                url: 'ajax.php',
                type: 'POST',
                dataType: 'json',
                timeout: 60000,
                data: {
                    module: 'convergentdashboard',
                    command: 'status_section',
                    section: section,
                    fresh: fresh ? 1 : 0
                },
                success: function(response) {
                    if (response && response.status && typeof response.html === 'string') {
                        $container.html(response.html);
                        self.afterStatusSectionLoaded(section, $container);
                    } else {
                        self.showSectionError($container, section,
                            (response && response.message) || 'Unexpected response from server');
                    }
                },
                error: function(jqXHR, status, error) {
                    if (status === 'abort') {
                        return;
                    }
                    self.showSectionError($container, section,
                        status === 'timeout' ? 'Timed out' : (error || status || 'Request failed'));
                },
                complete: function(jqXHR) {
                    if (self._sectionRequests[section] === jqXHR) {
                        delete self._sectionRequests[section];
                        $container.removeClass('cvg-section-refreshing');
                    }
                }
            });
            this._sectionRequests[section] = xhr;
        },

        // Wire up anything outside a panel that depends on what it reported
        afterStatusSectionLoaded: function(section, $container) {
            if (section === 'service') {
                // The Quick Actions test is only meaningful once the service is set up
                var ready = String($container.find('#cvg-service-panel').data('all-ready')) === '1';
                $('#btn-test-connection').prop('disabled', !ready);
            }
        },

        showSectionError: function($container, section, message) {
            var title = $container.find('.panel-title').first().html() || this.escapeHtml(section);
            $container.html(
                '<div class="panel panel-danger">'
                + '<div class="panel-heading"><h3 class="panel-title">' + title + '</h3></div>'
                + '<div class="panel-body">'
                + '<i class="fa fa-times-circle"></i> Could not load this section: ' + this.escapeHtml(message)
                + ' <button type="button" class="btn btn-default btn-sm btn-cvg-section-retry" data-section="'
                + this.escapeHtml(section) + '" style="margin-left: 10px;"><i class="fa fa-refresh"></i> Retry</button>'
                + '</div></div>'
            );
        },

        // Initialize password toggle buttons
        initPasswordToggles: function() {
            $('.btn-toggle-password').on('click', function() {
                var targetId = $(this).data('target');
                var $input = $('#' + targetId);
                var $icon = $(this).find('i');

                if ($input.attr('type') === 'password') {
                    $input.attr('type', 'text');
                    $icon.removeClass('fa-eye').addClass('fa-eye-slash');
                } else {
                    $input.attr('type', 'password');
                    $icon.removeClass('fa-eye-slash').addClass('fa-eye');
                }
            });
        },

        // Perform service action (start, stop, restart, enable, disable)
        serviceAction: function(action) {
            // Guard: if a request for this action is already in flight, drop the duplicate
            if (this._pendingActions[action]) {
                return;
            }
            this._pendingActions[action] = true;

            var self = this;
            var $btn = $('.btn-service-action[data-action="' + action + '"]');
            var originalHtml = $btn.html();

            $btn.prop('disabled', true).html('<span class="loading-spinner"></span> ' + action + '...');

            $.ajax({
                url: 'ajax.php',
                type: 'POST',
                dataType: 'json',
                data: {
                    module: 'convergentdashboard',
                    command: 'service_action',
                    action: action
                },
                success: function(response) {
                    if (response.status) {
                        self.showResult('success', response.message);
                        // Refresh status after action
                        setTimeout(function() {
                            self.refreshStatus();
                        }, 1000);
                    } else {
                        self.showResult('danger', response.message);
                    }
                },
                error: function(xhr, status, error) {
                    self.showResult('danger', 'Request failed: ' + error);
                },
                complete: function() {
                    delete self._pendingActions[action];
                    $btn.prop('disabled', false).html(originalHtml);
                }
            });
        },

        // Refresh the prerequisites and service panels in place (no page
        // reload, so nothing can replay a previous POST). Prerequisites are
        // re-detected rather than taken from the server's short-lived cache.
        refreshStatus: function() {
            $('#btn-refresh-status').prop('disabled', true)
                .html('<span class="loading-spinner"></span> Refreshing...');
            this.loadStatusSection('prereqs', true);
            this.loadStatusSection('service', false);
        },

        // Check for updates
        checkForUpdates: function() {
            var self = this;
            var $btn = $('#btn-check-update');
            var $status = $('#update-status');
            var originalHtml = $btn.html();

            $btn.prop('disabled', true).html('<span class="loading-spinner"></span> Checking...');

            $.ajax({
                url: 'ajax.php',
                type: 'POST',
                dataType: 'json',
                data: {
                    module: 'convergentdashboard',
                    command: 'check_update'
                },
                success: function(response) {
                    $btn.prop('disabled', false).html(originalHtml);
                    if (response.update_available) {
                        var html = '<span class="text-success"><i class="fa fa-arrow-circle-up"></i> Update available: v' + self.escapeHtml(response.latest_version) + '</span>';
                        if (response.release_notes) {
                            html += '<br><small class="text-muted">' + self.escapeHtml(response.release_notes) + '</small>';
                        }
                        html += '<br><button type="button" class="btn btn-success btn-sm" id="btn-download-install" style="margin-top: 8px;"'
                              + ' data-version="' + self.escapeHtml(response.latest_version) + '"'
                              + ' data-sha256="' + self.escapeHtml(response.sha256 || '') + '">'
                              + '<i class="fa fa-download"></i> Download &amp; Install v' + self.escapeHtml(response.latest_version)
                              + '</button>';
                        $status.html(html);

                        // Bind the download button
                        $('#btn-download-install').on('click', function() {
                            var version = $(this).data('version');
                            var sha256 = $(this).data('sha256');
                            self.downloadAndInstall(version, sha256);
                        });
                    } else {
                        $status.html('<span class="text-muted"><i class="fa fa-check-circle"></i> ' + self.escapeHtml(response.message) + '</span>');
                    }
                },
                error: function(xhr, status, error) {
                    $btn.prop('disabled', false).html(originalHtml);
                    $status.html('<span class="text-danger"><i class="fa fa-times-circle"></i> Check failed: ' + error + '</span>');
                }
            });
        },

        // Download and install an update
        downloadAndInstall: function(version, sha256) {
            var self = this;
            var $btn = $('#btn-download-install');
            var $status = $('#update-status');

            $btn.prop('disabled', true).html('<span class="loading-spinner"></span> Downloading...');

            // Step 1: Download
            $.ajax({
                url: 'ajax.php',
                type: 'POST',
                dataType: 'json',
                data: {
                    module: 'convergentdashboard',
                    command: 'download_update',
                    version: version
                },
                success: function(response) {
                    if (response.status) {
                        $btn.html('<span class="loading-spinner"></span> Installing...');
                        $status.prepend('<br><small class="text-muted">Downloaded. Installing — this may take a minute...</small>');

                        // Step 2: Apply
                        $.ajax({
                            url: 'ajax.php',
                            type: 'POST',
                            dataType: 'json',
                            timeout: 150000, // 2.5 min for npm ci
                            data: {
                                module: 'convergentdashboard',
                                command: 'apply_update',
                                version: version,
                                sha256: sha256 || ''
                            },
                            success: function(applyResponse) {
                                // Build steps list if available
                                var stepsHtml = '';
                                if (applyResponse.steps && applyResponse.steps.length > 0) {
                                    stepsHtml = '<ul style="margin-top:8px;margin-bottom:8px;">';
                                    for (var i = 0; i < applyResponse.steps.length; i++) {
                                        stepsHtml += '<li>' + self.escapeHtml(applyResponse.steps[i]) + '</li>';
                                    }
                                    stepsHtml += '</ul>';
                                }
                                if (applyResponse.status) {
                                    $status.html('<span class="text-success"><i class="fa fa-check-circle"></i> '
                                        + self.escapeHtml(applyResponse.message)
                                        + '</span>' + stepsHtml + '<em>Reloading page...</em>');
                                    setTimeout(function() { location.reload(); }, 3000);
                                } else {
                                    var errHtml = '<span class="text-danger"><i class="fa fa-times-circle"></i> Install failed: '
                                        + self.escapeHtml(applyResponse.message) + '</span>' + stepsHtml;
                                    if (applyResponse.npm_output) {
                                        errHtml += '<pre style="max-height:200px;overflow:auto;margin-top:8px;">' + self.escapeHtml(applyResponse.npm_output) + '</pre>';
                                    }
                                    errHtml += '<br><button type="button" class="btn btn-warning btn-sm" style="margin-top:8px;" onclick="location.reload()">'
                                        + '<i class="fa fa-refresh"></i> Refresh</button>';
                                    $status.html(errHtml);
                                }
                            },
                            error: function(xhr, status, error) {
                                $status.html('<span class="text-danger"><i class="fa fa-times-circle"></i> Install request failed: '
                                    + error + '</span>'
                                    + '<br><small class="text-muted">The update may still be in progress. Wait a moment and refresh.</small>'
                                    + '<br><button type="button" class="btn btn-warning btn-sm" style="margin-top:8px;" onclick="location.reload()">'
                                    + '<i class="fa fa-refresh"></i> Refresh</button>');
                            }
                        });
                    } else {
                        $btn.prop('disabled', false).html('<i class="fa fa-download"></i> Retry Download');
                        $status.prepend('<br><span class="text-danger">Download failed: ' + self.escapeHtml(response.message) + '</span>');
                    }
                },
                error: function(xhr, status, error) {
                    $btn.prop('disabled', false).html('<i class="fa fa-download"></i> Retry Download');
                    $status.prepend('<br><span class="text-danger">Download request failed: ' + error + '</span>');
                }
            });
        },

        // Test WebSocket connection
        testConnection: function() {
            var self = this;
            var $btn = $('#btn-test-connection');
            var originalHtml = $btn.html();

            $btn.prop('disabled', true).html('<span class="loading-spinner"></span> Testing...');

            $.ajax({
                url: 'ajax.php',
                type: 'POST',
                dataType: 'json',
                data: {
                    module: 'convergentdashboard',
                    command: 'test_connection'
                },
                success: function(response) {
                    if (response.status) {
                        self.showResult('success', response.message + ' (' + response.url + ')');
                    } else {
                        self.showResult('warning', response.message);
                    }
                },
                error: function(xhr, status, error) {
                    self.showResult('danger', 'Connection test failed: ' + error);
                },
                complete: function() {
                    $btn.prop('disabled', false).html(originalHtml);
                }
            });
        },

        // Trigger fwconsole certificates --updateall via the root hook
        updateCertificates: function() {
            if (this._pendingActions['updateCerts']) {
                return;
            }
            this._pendingActions['updateCerts'] = true;

            var self = this;
            var $btn = $('#btn-update-certificates');
            var $result = $('#cert-action-result');
            var originalHtml = $btn.html();

            $btn.prop('disabled', true).html('<span class="loading-spinner"></span> Renewing — this may take a few minutes...');
            $result.removeClass().addClass('alert alert-info').html(
                '<i class="fa fa-spinner fa-spin"></i> Running fwconsole certificates --updateall. Please wait...'
            ).fadeIn();

            $.ajax({
                url: 'ajax.php',
                type: 'POST',
                dataType: 'json',
                // Must exceed the server-side runHook() 180s timeout
                timeout: 200000,
                data: {
                    module: 'convergentdashboard',
                    command: 'update_certificates'
                },
                success: function(response) {
                    var html = '<strong>' + self.escapeHtml(response.message || '') + '</strong>';
                    if (response.output) {
                        html += '<pre style="max-height:300px;overflow:auto;margin-top:8px;">'
                              + self.escapeHtml(response.output) + '</pre>';
                    }
                    if (response.status) {
                        html += '<em>Reloading to refresh certificate info...</em>';
                        $result.removeClass().addClass('alert alert-success').html(html);
                        setTimeout(function() { self.reloadPage(); }, 3000);
                    } else {
                        $result.removeClass().addClass('alert alert-danger').html(html);
                    }
                },
                error: function(xhr, status, error) {
                    $result.removeClass().addClass('alert alert-danger').html(
                        '<strong>Request failed:</strong> ' + self.escapeHtml(error)
                        + '<br><small class="text-muted">The renewal may still be running on the server. '
                        + 'Check /tmp/convergent-updatecertificates.log, then refresh this page.</small>'
                    );
                },
                complete: function() {
                    delete self._pendingActions['updateCerts'];
                    $btn.prop('disabled', false).html(originalHtml);
                }
            });
        },

        // Auto-detect credentials for a specific type and update form fields
        autoDetectCredentials: function(type) {
            var self = this;
            var $btn = $('.btn-auto-detect[data-type="' + type + '"]');
            var originalHtml = $btn.html();

            $btn.prop('disabled', true).html('<span class="loading-spinner"></span> Detecting...');

            $.ajax({
                url: 'ajax.php',
                type: 'POST',
                dataType: 'json',
                data: {
                    module: 'convergentdashboard',
                    command: 'get_credentials'
                },
                success: function(response) {
                    if (response.status && response.credentials) {
                        self.detectedCredentials = response.credentials;
                        self.fillCredentialFields(type, response.credentials);
                        self.showSettingsResult('success', type.toUpperCase() + ' credentials updated from auto-detection');
                    } else {
                        self.showSettingsResult('danger', 'Failed to detect credentials');
                    }
                },
                error: function(xhr, status, error) {
                    self.showSettingsResult('danger', 'Detection failed: ' + error);
                },
                complete: function() {
                    $btn.prop('disabled', false).html(originalHtml);
                }
            });
        },

        // Auto-detect all credentials and save to DB
        autoDetectAllCredentials: function() {
            var self = this;
            var $btn = $('#btn-auto-detect-all');
            var originalHtml = $btn.html();

            $btn.prop('disabled', true).html('<span class="loading-spinner"></span> Detecting...');

            $.ajax({
                url: 'ajax.php',
                type: 'POST',
                dataType: 'json',
                data: {
                    module: 'convergentdashboard',
                    command: 'auto_detect_credentials'
                },
                success: function(response) {
                    if (response.status) {
                        self.showSettingsResult('success', 'All credentials auto-detected and saved. Reloading page...');
                        setTimeout(function() {
                            self.reloadPage();
                        }, 1500);
                    } else {
                        self.showSettingsResult('danger', 'Failed to auto-detect credentials');
                    }
                },
                error: function(xhr, status, error) {
                    self.showSettingsResult('danger', 'Auto-detection failed: ' + error);
                },
                complete: function() {
                    $btn.prop('disabled', false).html(originalHtml);
                }
            });
        },

        // Fill form fields with detected credentials
        fillCredentialFields: function(type, credentials) {
            if (type === 'ami' && credentials.ami) {
                $('#ami_host').val(credentials.ami.host || '127.0.0.1');
                $('#ami_port').val(credentials.ami.port || '5038');
                $('#ami_username').val(credentials.ami.username || '');
                $('#ami_password').val(credentials.ami.password || '');
            } else if (type === 'ari' && credentials.ari) {
                $('#ari_url').val(credentials.ari.url || 'http://127.0.0.1:8088');
                $('#ari_username').val(credentials.ari.user || '');
                $('#ari_password').val(credentials.ari.password || '');
            } else if (type === 'graphql' && credentials.graphql) {
                $('#gql_url').val(credentials.graphql.url || '');
                $('#gql_token_url').val(credentials.graphql.token_url || '');
                $('#gql_client_id').val(credentials.graphql.client_id || '');
                $('#gql_client_secret').val(credentials.graphql.client_secret || '');
            } else if (type === 'ssl' && credentials.ssl) {
                $('#ssl_cert_path').val(credentials.ssl.cert || '');
                $('#ssl_key_path').val(credentials.ssl.key || '');
            }
        },

        // Copy detected credentials to settings (from credentials tab)
        copyToSettings: function(type) {
            var self = this;

            // First fetch the credentials
            $.ajax({
                url: 'ajax.php',
                type: 'POST',
                dataType: 'json',
                data: {
                    module: 'convergentdashboard',
                    command: 'get_credentials'
                },
                success: function(response) {
                    if (response.status && response.credentials) {
                        self.detectedCredentials = response.credentials;
                        // Switch to settings tab
                        $('a[href="#settings"]').tab('show');
                        // Fill the fields
                        setTimeout(function() {
                            self.fillCredentialFields(type, response.credentials);
                            self.showSettingsResult('success', type.toUpperCase() + ' credentials copied. Click "Save Settings" to save.');
                        }, 300);
                    } else {
                        self.showCredsResult('danger', 'Failed to fetch credentials');
                    }
                },
                error: function(xhr, status, error) {
                    self.showCredsResult('danger', 'Failed to fetch credentials: ' + error);
                }
            });
        },

        // Copy all detected credentials to settings
        copyAllToSettings: function() {
            var self = this;

            $.ajax({
                url: 'ajax.php',
                type: 'POST',
                dataType: 'json',
                data: {
                    module: 'convergentdashboard',
                    command: 'get_credentials'
                },
                success: function(response) {
                    if (response.status && response.credentials) {
                        self.detectedCredentials = response.credentials;
                        // Switch to settings tab
                        $('a[href="#settings"]').tab('show');
                        // Fill all fields
                        setTimeout(function() {
                            self.fillCredentialFields('ami', response.credentials);
                            self.fillCredentialFields('ari', response.credentials);
                            self.fillCredentialFields('graphql', response.credentials);
                            self.fillCredentialFields('ssl', response.credentials);
                            self.showSettingsResult('success', 'All detected credentials copied. Click "Save Settings" to save.');
                        }, 300);
                    } else {
                        self.showCredsResult('danger', 'Failed to fetch credentials');
                    }
                },
                error: function(xhr, status, error) {
                    self.showCredsResult('danger', 'Failed to fetch credentials: ' + error);
                }
            });
        },

        // Save settings and restart service
        saveAndRestart: function() {
            var self = this;
            var $form = $('#convergent-settings-form');
            var $btn = $('#btn-save-and-restart');
            var originalHtml = $btn.html();

            $btn.prop('disabled', true).html('<span class="loading-spinner"></span> Saving...');

            // First submit the form
            $.ajax({
                url: '',
                type: 'POST',
                data: $form.serialize(),
                success: function() {
                    // Then restart service
                    self.serviceAction('restart');
                    self.showSettingsResult('success', 'Settings saved. Service restarting...');
                },
                error: function(xhr, status, error) {
                    self.showSettingsResult('danger', 'Save failed: ' + error);
                },
                complete: function() {
                    $btn.prop('disabled', false).html(originalHtml);
                }
            });
        },

        // Show result in action-result div (status tab)
        showResult: function(type, message) {
            var $result = $('#action-result');
            $result.removeClass('alert-success alert-danger alert-warning alert-info')
                   .addClass('alert-' + type)
                   .html(message)
                   .fadeIn();

            // Auto-hide after 10 seconds for success messages
            if (type === 'success') {
                setTimeout(function() {
                    $result.fadeOut();
                }, 10000);
            }
        },

        // Show result in settings tab
        showSettingsResult: function(type, message) {
            var $result = $('#settings-action-result');
            if ($result.length === 0) {
                $result = $('#action-result');
            }
            $result.removeClass('alert-success alert-danger alert-warning alert-info')
                   .addClass('alert-' + type)
                   .html(message)
                   .fadeIn();

            if (type === 'success') {
                setTimeout(function() {
                    $result.fadeOut();
                }, 10000);
            }
        },

        // Show result in credentials tab
        showCredsResult: function(type, message) {
            var $result = $('#creds-action-result');
            $result.removeClass('alert-success alert-danger alert-warning alert-info')
                   .addClass('alert-' + type)
                   .html(message)
                   .fadeIn();

            if (type === 'success') {
                setTimeout(function() {
                    $result.fadeOut();
                }, 10000);
            }
        },

        // Setup systemd service and sudoers
        setupService: function() {
            var self = this;
            var $btn = $('#btn-setup-service');
            var $result = $('#setup-result');
            var originalHtml = $btn.html();

            $btn.prop('disabled', true).html('<span class="loading-spinner"></span> Setting up service...');

            $.ajax({
                url: 'ajax.php',
                type: 'POST',
                dataType: 'json',
                data: {
                    module: 'convergentdashboard',
                    command: 'setup_service'
                },
                success: function(response) {
                    if (response.status) {
                        var msg = '<strong>' + response.message + '</strong>';
                        if (response.details && response.details.length > 0) {
                            msg += '<ul style="margin-top: 10px; margin-bottom: 0;">';
                            for (var i = 0; i < response.details.length; i++) {
                                msg += '<li>' + response.details[i] + '</li>';
                            }
                            msg += '</ul>';
                        }
                        // Show nvm info if applicable
                        if (response.using_nvm) {
                            msg += '<p style="margin-top: 10px;"><i class="fa fa-info-circle"></i> <strong>Using nvm-managed Node.js:</strong></p>';
                            msg += '<ul><li>Node: <code>' + self.escapeHtml(response.node_path || '') + '</code></li></ul>';
                        }
                        msg += '<br><em>Refreshing page...</em>';
                        $result.removeClass('alert-danger alert-warning alert-info').addClass('alert-success').html(msg).fadeIn();

                        // Reload page after short delay
                        setTimeout(function() {
                            location.reload();
                        }, 2000);
                    } else if (response.manual_setup) {
                        // Manual setup required - show commands
                        var msg = '<strong>' + response.message + '</strong>';
                        // Show nvm info if applicable
                        if (response.using_nvm) {
                            msg += '<div class="alert alert-info" style="margin-top: 10px; margin-bottom: 10px;">';
                            msg += '<i class="fa fa-info-circle"></i> <strong>Note:</strong> The service is configured to use nvm-managed Node.js:';
                            msg += '<br>Node: <code>' + self.escapeHtml(response.node_path || '') + '</code>';
                            msg += '</div>';
                        }
                        msg += '<p style="margin-top: 15px;">Copy and run the following commands as root on your FreePBX server:</p>';
                        msg += '<pre style="background: #1e1e1e; color: #d4d4d4; padding: 15px; border-radius: 4px; overflow-x: auto; max-height: 400px;">';
                        for (var i = 0; i < response.commands.length; i++) {
                            var line = response.commands[i];
                            // Syntax highlight comments
                            if (line.indexOf('#') === 0) {
                                msg += '<span style="color: #6a9955;">' + self.escapeHtml(line) + '</span>\n';
                            } else if (line === '') {
                                msg += '\n';
                            } else {
                                msg += self.escapeHtml(line) + '\n';
                            }
                        }
                        msg += '</pre>';
                        msg += '<button type="button" class="btn btn-default btn-sm" onclick="Convergent.copySetupCommands()"><i class="fa fa-copy"></i> Copy Commands</button>';
                        msg += '<button type="button" class="btn btn-info btn-sm" style="margin-left: 10px;" onclick="location.reload()"><i class="fa fa-refresh"></i> Refresh After Running</button>';

                        // Store commands for copy function
                        self.setupCommands = response.commands.join('\n');

                        $result.removeClass('alert-success alert-danger').addClass('alert-warning').html(msg).fadeIn();
                        $btn.prop('disabled', false).html(originalHtml);
                    } else {
                        var msg = '<strong>' + response.message + '</strong>';
                        if (response.errors && response.errors.length > 0) {
                            msg += '<ul style="margin-top: 10px; margin-bottom: 0;">';
                            for (var i = 0; i < response.errors.length; i++) {
                                msg += '<li class="text-danger">' + response.errors[i] + '</li>';
                            }
                            msg += '</ul>';
                        }
                        if (response.details && response.details.length > 0) {
                            msg += '<p style="margin-top: 10px;"><strong>Completed:</strong></p><ul>';
                            for (var i = 0; i < response.details.length; i++) {
                                msg += '<li class="text-success">' + response.details[i] + '</li>';
                            }
                            msg += '</ul>';
                        }
                        $result.removeClass('alert-success alert-info').addClass('alert-danger').html(msg).fadeIn();
                        $btn.prop('disabled', false).html(originalHtml);
                    }
                },
                error: function(xhr, status, error) {
                    $result.removeClass('alert-success alert-info').addClass('alert-danger')
                           .html('<strong>Setup failed:</strong> ' + error)
                           .fadeIn();
                    $btn.prop('disabled', false).html(originalHtml);
                }
            });
        },

        // Copy setup commands to clipboard
        copySetupCommands: function() {
            var self = this;
            if (self.setupCommands) {
                navigator.clipboard.writeText(self.setupCommands).then(function() {
                    alert('Commands copied to clipboard!');
                }).catch(function() {
                    // Fallback for older browsers
                    var textarea = document.createElement('textarea');
                    textarea.value = self.setupCommands;
                    document.body.appendChild(textarea);
                    textarea.select();
                    document.execCommand('copy');
                    document.body.removeChild(textarea);
                    alert('Commands copied to clipboard!');
                });
            }
        },

        // Check GitHub for a newer module version
        checkModuleUpdate: function() {
            var self = this;
            var $btn    = $('#btn-check-module-update');
            var $status = $('#module-update-status');
            var originalHtml = $btn.html();

            $btn.prop('disabled', true).html('<span class="loading-spinner"></span> Checking...');
            $status.html('');

            $.ajax({
                url: 'ajax.php',
                type: 'POST',
                dataType: 'json',
                data: {
                    module: 'convergentdashboard',
                    command: 'check_module_update'
                },
                success: function(response) {
                    $btn.prop('disabled', false).html(originalHtml);
                    if (!response.status) {
                        $status.html('<span class="text-danger"><i class="fa fa-times-circle"></i> ' + self.escapeHtml(response.message) + '</span>');
                        return;
                    }
                    if (response.update_available) {
                        var html = '<span class="text-success"><i class="fa fa-arrow-circle-up"></i> ' + self.escapeHtml(response.message) + '</span>';
                        if (response.release_notes) {
                            html += '<br><small class="text-muted">' + self.escapeHtml(response.release_notes) + '</small>';
                        }
                        html += '<br><button type="button" class="btn btn-success btn-sm" id="btn-install-module-update" style="margin-top: 8px;"'
                              + ' data-tag="' + self.escapeHtml(response.tag_name) + '"'
                              + ' data-zipball="' + self.escapeHtml(response.zipball_url) + '">'
                              + '<i class="fa fa-download"></i> Install v' + self.escapeHtml(response.latest_version) + '</button>';
                        $status.html(html);

                        $('#btn-install-module-update').on('click', function() {
                            self.installModuleUpdate($(this).data('tag'), $(this).data('zipball'));
                        });
                    } else {
                        $status.html('<span class="text-muted"><i class="fa fa-check-circle"></i> ' + self.escapeHtml(response.message) + '</span>');
                    }
                },
                error: function(xhr, status, error) {
                    $btn.prop('disabled', false).html(originalHtml);
                    $status.html('<span class="text-danger"><i class="fa fa-times-circle"></i> Check failed: ' + error + '</span>');
                }
            });
        },

        // Re-download and reinstall the latest release regardless of version.
        // Useful for testing the update flow when already on the newest version.
        forceReinstallModule: function() {
            var self = this;
            var $btn    = $('#btn-force-reinstall-module');
            var $status = $('#module-update-status');
            var originalHtml = $btn.html();

            if (!window.confirm('Re-download and reinstall the latest release now? '
                    + 'This runs the full update flow even if you are already up to date.')) {
                return;
            }

            $btn.prop('disabled', true).html('<span class="loading-spinner"></span> Fetching latest…');
            $status.html('<span class="text-info"><i class="fa fa-spinner fa-spin"></i> Looking up the latest release…</span>');

            // Reuse the update check purely to resolve the latest tag + zipball URL,
            // then install unconditionally (the backend ma install --force re-runs
            // even on the same version).
            $.ajax({
                url: 'ajax.php',
                type: 'POST',
                dataType: 'json',
                data: {
                    module:  'convergentdashboard',
                    command: 'check_module_update'
                },
                success: function(response) {
                    if (response.status && response.tag_name && response.zipball_url) {
                        // Keep this button disabled through the install (installModuleUpdate
                        // drives #btn-install-module-update, which doesn't exist in this flow).
                        // installModuleUpdate restores it on failure; success reloads the page.
                        $btn.html('<span class="loading-spinner"></span> Reinstalling…');
                        self.installModuleUpdate(response.tag_name, response.zipball_url);
                    } else {
                        $status.html('<span class="text-danger"><i class="fa fa-times-circle"></i> '
                            + 'Could not resolve a release to reinstall: '
                            + self.escapeHtml(response.message || 'no release data') + '</span>');
                        $btn.prop('disabled', false).html(originalHtml);
                    }
                },
                error: function(xhr, status, error) {
                    $status.html('<span class="text-danger"><i class="fa fa-times-circle"></i> Request failed: '
                        + self.escapeHtml(error) + '</span>');
                    $btn.prop('disabled', false).html(originalHtml);
                }
            });
        },

        // Download and install a module update from GitHub. The server copies the
        // files synchronously, then registers the new version (fwconsole ma install
        // + reload) in a detached background job; we poll for its completion rather
        // than holding one long request open (which the server can time out and kill).
        installModuleUpdate: function(tagName, zipballUrl) {
            var self = this;
            var $btn    = $('#btn-install-module-update');
            var $status = $('#module-update-status');

            $btn.prop('disabled', true).html('<span class="loading-spinner"></span> Installing...');
            $status.html('<span class="text-info"><i class="fa fa-spinner fa-spin"></i> Downloading and copying files…</span>');

            $.ajax({
                url: 'ajax.php',
                type: 'POST',
                dataType: 'json',
                // Covers only the download + extract + copy; the slow fwconsole work
                // is backgrounded and tracked via polling below.
                timeout: 120000,
                data: {
                    module:      'convergentdashboard',
                    command:     'install_module_update',
                    tag_name:    tagName,
                    zipball_url: zipballUrl
                },
                success: function(response) {
                    if (response.status && response.in_progress) {
                        // Files copied; registration job launched — poll for completion.
                        self.pollModuleUpdateStatus(0);
                    } else if (response.status) {
                        // No background job (shouldn't normally happen) — treat as done.
                        $status.html('<span class="text-success"><i class="fa fa-check-circle"></i> ' + self.escapeHtml(response.message) + '</span>');
                        setTimeout(function() { location.reload(); }, 3000);
                    } else {
                        // Download / extract / copy / no-fwconsole failure (synchronous).
                        var html = '<span class="text-danger"><i class="fa fa-times-circle"></i> ' + self.escapeHtml(response.message) + '</span>';
                        if (response.output) {
                            html += '<br><pre class="text-muted" style="max-height:160px;overflow:auto;white-space:pre-wrap;">'
                                  + self.escapeHtml(response.output) + '</pre>';
                        }
                        $status.html(html);
                        self.restoreModuleButtons();
                    }
                },
                error: function(xhr, status, error) {
                    $status.html('<span class="text-danger"><i class="fa fa-times-circle"></i> Request failed: ' + self.escapeHtml(error)
                        + '</span><br><small class="text-muted">If the new files landed, finish from a shell: '
                        + 'fwconsole ma install convergentdashboard --force &amp;&amp; fwconsole reload</small>');
                    self.restoreModuleButtons();
                }
            });
        },

        // Poll the background registration job until it reports done (or we give up).
        pollModuleUpdateStatus: function(attempt) {
            var self = this;
            var $status = $('#module-update-status');
            var INTERVAL_MS  = 3000;
            var MAX_ATTEMPTS = 80; // ~4 min ceiling at 3s

            $.ajax({
                url: 'ajax.php',
                type: 'POST',
                dataType: 'json',
                data: {
                    module:  'convergentdashboard',
                    command: 'module_update_status'
                },
                success: function(resp) {
                    if (resp.done) {
                        if (resp.status) {
                            $status.html('<span class="text-success"><i class="fa fa-check-circle"></i> ' + self.escapeHtml(resp.message) + '</span>');
                            // Version is registered; refresh to show it (reload finishes in the background).
                            setTimeout(function() { location.reload(); }, 1500);
                        } else {
                            var html = '<span class="text-danger"><i class="fa fa-times-circle"></i> ' + self.escapeHtml(resp.message) + '</span>';
                            if (resp.output) {
                                html += '<br><pre class="text-muted" style="max-height:160px;overflow:auto;white-space:pre-wrap;">'
                                      + self.escapeHtml(resp.output) + '</pre>';
                            }
                            $status.html(html);
                            self.restoreModuleButtons();
                        }
                        return; // stop polling
                    }

                    if (attempt >= MAX_ATTEMPTS) {
                        $status.html('<span class="text-warning"><i class="fa fa-clock-o"></i> Still registering after '
                            + Math.round((MAX_ATTEMPTS * INTERVAL_MS) / 1000) + 's. It may still finish — check '
                            + 'the Module Version above after a moment, or '
                            + '/tmp/convergent-modregister.log on the server.</span>');
                        self.restoreModuleButtons();
                        return;
                    }

                    $status.html('<span class="text-info"><i class="fa fa-spinner fa-spin"></i> Registering the new version… ('
                        + ((attempt + 1) * (INTERVAL_MS / 1000)) + 's)</span>');
                    setTimeout(function() { self.pollModuleUpdateStatus(attempt + 1); }, INTERVAL_MS);
                },
                error: function() {
                    // A reload can briefly disrupt the web tier; keep polling unless we've hit the ceiling.
                    if (attempt >= MAX_ATTEMPTS) {
                        $status.html('<span class="text-warning"><i class="fa fa-clock-o"></i> Lost contact while polling. '
                            + 'Refresh the page to check the installed version.</span>');
                        self.restoreModuleButtons();
                        return;
                    }
                    setTimeout(function() { self.pollModuleUpdateStatus(attempt + 1); }, INTERVAL_MS);
                }
            });
        },

        // Reset both module-update trigger buttons to their idle state.
        restoreModuleButtons: function() {
            $('#btn-install-module-update').prop('disabled', false).html('<i class="fa fa-download"></i> Retry');
            $('#btn-force-reinstall-module').prop('disabled', false).html('<i class="fa fa-recycle"></i> Force Reinstall');
        },

        // HTML escape helper
        escapeHtml: function(text) {
            var div = document.createElement('div');
            div.appendChild(document.createTextNode(text));
            return div.innerHTML;
        }
    };

    // Make Convergent available globally for onclick handlers
    window.Convergent = Convergent;

    // Initialize on document ready
    $(document).ready(function() {
        Convergent.init();
    });

})(jQuery);
