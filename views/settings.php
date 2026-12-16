<?php
/**
 * Convergent Dashboard Server - Settings View
 *
 * Reorganized form with Core Settings and credential sections with Re-detect buttons
 */

if (!defined('FREEPBX_IS_AUTH')) { die('No direct script access allowed'); }

$cfg = $config['config'] ?? [];
?>

<form method="post" action="" class="fpbx-submit" id="convergent-settings-form">
    <input type="hidden" name="action" value="save_settings">

    <!-- Core Settings -->
    <div class="panel panel-primary">
        <div class="panel-heading">
            <h3 class="panel-title"><i class="fa fa-cog"></i> Core Settings</h3>
        </div>
        <div class="panel-body">
            <!-- Dashboard URL -->
            <div class="form-group">
                <label for="dashboard_url">Dashboard URL</label>
                <input type="text" class="form-control" id="dashboard_url" name="dashboard_url"
                       value="<?php echo htmlspecialchars($cfg['dashboard_url']['value'] ?? ''); ?>"
                       placeholder="https://dashboard.example.com">
                <p class="help-block">URL of the Convergent Dashboard server (for updates and API communication)</p>
            </div>

            <!-- API Key -->
            <div class="form-group">
                <label for="convergent_api_key">Convergent API Key <span class="text-danger">*</span></label>
                <div class="input-group">
                    <input type="password" class="form-control" id="convergent_api_key" name="convergent_api_key"
                           value="<?php echo htmlspecialchars($cfg['convergent_api_key']['value'] ?? ''); ?>"
                           placeholder="Enter your Convergent Dashboard API key" required>
                    <span class="input-group-btn">
                        <button class="btn btn-default btn-toggle-password" type="button" data-target="convergent_api_key">
                            <i class="fa fa-eye"></i>
                        </button>
                    </span>
                </div>
                <p class="help-block">API key for authenticating with the Convergent Dashboard</p>
            </div>

            <!-- WebSocket Port -->
            <div class="row">
                <div class="col-md-4">
                    <div class="form-group">
                        <label for="client_wss_port">Client WebSocket Port</label>
                        <input type="number" class="form-control" id="client_wss_port" name="client_wss_port"
                               value="<?php echo htmlspecialchars($cfg['client_wss_port']['value'] ?? '18443'); ?>"
                               min="1024" max="65535">
                        <p class="help-block">Port for WebSocket connections (default: 18443)</p>
                    </div>
                </div>
                <div class="col-md-8">
                    <div class="alert alert-warning" style="margin-top: 25px;">
                        <i class="fa fa-exclamation-triangle"></i>
                        <strong>Firewall Note:</strong> This port must be allowed through your firewall for clients to connect.
                        <br>Example: <code>firewall-cmd --permanent --add-port=18443/tcp && firewall-cmd --reload</code>
                    </div>
                </div>
            </div>

            <!-- SSL Certificate Paths -->
            <div class="row">
                <div class="col-md-6">
                    <div class="form-group">
                        <label for="ssl_cert_path">SSL Certificate Path</label>
                        <input type="text" class="form-control" id="ssl_cert_path" name="ssl_cert_path"
                               value="<?php echo htmlspecialchars($cfg['ssl_cert_path']['value'] ?? ''); ?>"
                               placeholder="/etc/letsencrypt/live/example.com/fullchain.pem">
                    </div>
                </div>
                <div class="col-md-6">
                    <div class="form-group">
                        <label for="ssl_key_path">SSL Private Key Path</label>
                        <input type="text" class="form-control" id="ssl_key_path" name="ssl_key_path"
                               value="<?php echo htmlspecialchars($cfg['ssl_key_path']['value'] ?? ''); ?>"
                               placeholder="/etc/letsencrypt/live/example.com/privkey.pem">
                    </div>
                </div>
            </div>
            <p class="help-block">
                SSL certificates used by the WebSocket server. Auto-detected from FreePBX settings on install.
                Override here to use Let's Encrypt or other certificates.
            </p>

            <!-- Audio Port Range -->
            <div class="row">
                <div class="col-md-4">
                    <div class="form-group">
                        <label for="audio_port_start">Audio Port Start</label>
                        <input type="number" class="form-control" id="audio_port_start" name="audio_port_start"
                               value="<?php echo htmlspecialchars($cfg['audio_port_start']['value'] ?? '9000'); ?>"
                               min="1024" max="65535">
                    </div>
                </div>
                <div class="col-md-4">
                    <div class="form-group">
                        <label for="audio_port_end">Audio Port End</label>
                        <input type="number" class="form-control" id="audio_port_end" name="audio_port_end"
                               value="<?php echo htmlspecialchars($cfg['audio_port_end']['value'] ?? '10000'); ?>"
                               min="1024" max="65535">
                    </div>
                </div>
                <div class="col-md-4">
                    <p class="help-block" style="margin-top: 25px;">
                        Internal port range for Asterisk audio streaming.<br>
                        ~1000 ports = ~1000 concurrent transcriptions.
                    </p>
                </div>
            </div>
        </div>
    </div>

    <!-- Scheduled Restart -->
    <?php
        // Defaults mirror the Node-side defaults. Use ?? (not ?:) so a stored
        // empty string — which intentionally disables the schedule / means host
        // local time — survives instead of being replaced by the default.
        $restartSchedule = $cfg['restart_schedule']['value'] ?? '0 4 * * *';
        $restartDrain    = $cfg['restart_drain_timeout_seconds']['value'] ?? '120';
        $restartTz       = $cfg['restart_timezone']['value'] ?? '';
        $nextRestart     = method_exists($convergent ?? null, 'getNextRestartPreview')
            ? $convergent->getNextRestartPreview()
            : '';
    ?>
    <div class="panel panel-default">
        <div class="panel-heading">
            <h3 class="panel-title"><i class="fa fa-refresh"></i> Scheduled Restart</h3>
        </div>
        <div class="panel-body">
            <div class="alert alert-info">
                <i class="fa fa-info-circle"></i>
                The monitoring service can recycle itself on a schedule, draining active calls first.
                These values are read by the service <strong>at startup</strong> — a saved change applies
                after the next service restart (use <em>Save &amp; Restart Service</em> below to apply now).
            </div>
            <div class="row">
                <div class="col-md-5">
                    <div class="form-group">
                        <label for="restart_schedule">Restart Schedule (cron)</label>
                        <input type="text" class="form-control" id="restart_schedule" name="restart_schedule"
                               value="<?php echo htmlspecialchars($restartSchedule); ?>"
                               placeholder="0 4 * * *">
                        <p class="help-block">
                            5-field cron (min hour day-of-month month day-of-week), evaluated in the timezone
                            below. Leave blank to disable scheduled restarts. Example:
                            <code>0 4 * * *</code> = 4:00 AM daily.
                        </p>
                    </div>
                </div>
                <div class="col-md-3">
                    <div class="form-group">
                        <label for="restart_drain_timeout_seconds">Drain Timeout (seconds)</label>
                        <input type="number" class="form-control" id="restart_drain_timeout_seconds"
                               name="restart_drain_timeout_seconds"
                               value="<?php echo htmlspecialchars($restartDrain); ?>"
                               min="10" max="600">
                        <p class="help-block">How long to let in-progress calls finish before forcing the restart.</p>
                    </div>
                </div>
                <div class="col-md-4">
                    <div class="form-group">
                        <label for="restart_timezone">Restart Timezone</label>
                        <input type="text" class="form-control" id="restart_timezone" name="restart_timezone"
                               value="<?php echo htmlspecialchars($restartTz); ?>"
                               placeholder="America/Denver" list="restart_tz_list">
                        <datalist id="restart_tz_list">
                            <?php foreach (timezone_identifiers_list() as $tzName): ?>
                            <option value="<?php echo htmlspecialchars($tzName); ?>">
                            <?php endforeach; ?>
                        </datalist>
                        <p class="help-block">IANA timezone for the schedule. Blank = server local time.</p>
                    </div>
                </div>
            </div>
            <?php if ($nextRestart !== ''): ?>
            <p class="help-block">
                <i class="fa fa-clock-o"></i> Next scheduled restart:
                <strong><?php echo htmlspecialchars($nextRestart); ?></strong>
            </p>
            <?php endif; ?>
        </div>
    </div>

    <!-- Outbound Fax Trunks -->
    <?php
        $faxTrunkChoices = method_exists($convergent ?? null, 'getFaxTrunkChoices')
            ? $convergent->getFaxTrunkChoices()
            : [];
    ?>
    <div class="panel panel-default" id="cvg-fax-trunks">
        <div class="panel-heading">
            <h3 class="panel-title"><i class="fa fa-fax"></i> Outbound Fax Trunks</h3>
        </div>
        <div class="panel-body">
            <input type="hidden" name="fax_trunks_present" value="1">
            <p class="help-block" style="margin-top: 0;">
                Faxes sent from the dashboard go out on the first ticked trunk. If that trunk can't place
                the call (it's offline, missing, or the carrier refuses it), the next one is tried.
                A busy or unanswered fax number is not retried on another trunk.
                Drag the rows, or use the arrows, to set the order. Applies to the next fax once saved.
            </p>
            <ul class="list-group cvg-fax-trunk-list" style="margin-bottom: 10px;">
                <?php foreach ($faxTrunkChoices as $t): ?>
                <li class="list-group-item cvg-fax-trunk" style="cursor: move;">
                    <span class="pull-right float-right">
                        <button type="button" class="btn btn-xs btn-default cvg-fax-trunk-up" title="Move up"><i class="fa fa-arrow-up"></i></button>
                        <button type="button" class="btn btn-xs btn-default cvg-fax-trunk-down" title="Move down"><i class="fa fa-arrow-down"></i></button>
                    </span>
                    <i class="fa fa-bars text-muted" style="margin-right: 8px;"></i>
                    <label style="font-weight: normal; margin: 0;">
                        <input type="checkbox" name="fax_trunks[]" value="<?php echo htmlspecialchars($t['endpoint']); ?>"
                               <?php echo $t['chosen'] ? 'checked' : ''; ?>>
                        <strong><?php echo htmlspecialchars($t['label']); ?></strong>
                        <?php if ($t['label'] !== $t['endpoint']): ?>
                            <span class="text-muted">(<?php echo htmlspecialchars($t['endpoint']); ?>)</span>
                        <?php endif; ?>
                    </label>
                    <span class="cvg-fax-trunk-rank label label-primary" style="margin-left: 6px;"></span>
                    <?php if ($t['note'] !== ''): ?>
                        <br><small class="text-warning"><i class="fa fa-exclamation-triangle"></i> <?php echo htmlspecialchars($t['note']); ?></small>
                    <?php endif; ?>
                </li>
                <?php endforeach; ?>
            </ul>
            <div class="form-group" style="margin-bottom: 0;">
                <label for="fax_trunk_custom">Add a PJSIP endpoint that isn't a FreePBX trunk</label>
                <input type="text" class="form-control" id="fax_trunk_custom" name="fax_trunk_custom"
                       placeholder="e.g. my_carrier (comma-separate several; added after the ticked trunks)">
                <p class="help-block">Nothing ticked: faxes use <code>Bandwidth_Cloud</code>, as before.</p>
            </div>
        </div>
    </div>

    <!-- AMI Credentials -->
    <div class="panel panel-default">
        <div class="panel-heading">
            <h3 class="panel-title">
                <i class="fa fa-terminal"></i> AMI (Asterisk Manager Interface) Credentials
                <button type="button" class="btn btn-sm btn-info pull-right btn-auto-detect" data-type="ami">
                    <i class="fa fa-magic"></i> Re-detect
                </button>
            </h3>
        </div>
        <div class="panel-body">
            <div class="alert alert-info">
                <i class="fa fa-info-circle"></i>
                These credentials were auto-detected from <code>/etc/asterisk/manager.conf</code>.
                Click "Re-detect" to refresh or edit manually below.
            </div>
            <div class="row">
                <div class="col-md-6">
                    <div class="form-group">
                        <label for="ami_host">AMI Host</label>
                        <input type="text" class="form-control" id="ami_host" name="ami_host"
                               value="<?php echo htmlspecialchars($cfg['ami_host']['value'] ?? '127.0.0.1'); ?>"
                               placeholder="127.0.0.1">
                    </div>
                </div>
                <div class="col-md-6">
                    <div class="form-group">
                        <label for="ami_port">AMI Port</label>
                        <input type="number" class="form-control" id="ami_port" name="ami_port"
                               value="<?php echo htmlspecialchars($cfg['ami_port']['value'] ?? '5038'); ?>"
                               placeholder="5038">
                    </div>
                </div>
            </div>
            <div class="row">
                <div class="col-md-6">
                    <div class="form-group">
                        <label for="ami_username">AMI Username</label>
                        <input type="text" class="form-control" id="ami_username" name="ami_username"
                               value="<?php echo htmlspecialchars($cfg['ami_username']['value'] ?? ''); ?>">
                    </div>
                </div>
                <div class="col-md-6">
                    <div class="form-group">
                        <label for="ami_password">AMI Password</label>
                        <div class="input-group">
                            <input type="password" class="form-control" id="ami_password" name="ami_password"
                                   value="<?php echo htmlspecialchars($cfg['ami_password']['value'] ?? ''); ?>">
                            <span class="input-group-btn">
                                <button class="btn btn-default btn-toggle-password" type="button" data-target="ami_password">
                                    <i class="fa fa-eye"></i>
                                </button>
                            </span>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- ARI Credentials -->
    <div class="panel panel-default">
        <div class="panel-heading">
            <h3 class="panel-title">
                <i class="fa fa-code"></i> ARI (Asterisk REST Interface) Credentials
                <button type="button" class="btn btn-sm btn-info pull-right btn-auto-detect" data-type="ari">
                    <i class="fa fa-magic"></i> Re-detect
                </button>
            </h3>
        </div>
        <div class="panel-body">
            <div class="alert alert-info">
                <i class="fa fa-info-circle"></i>
                These credentials were auto-detected from <code>/etc/asterisk/ari.conf</code> and <code>http.conf</code>.
                Click "Re-detect" to refresh or edit manually below.
            </div>
            <div class="form-group">
                <label for="ari_url">ARI URL</label>
                <input type="text" class="form-control" id="ari_url" name="ari_url"
                       value="<?php echo htmlspecialchars($cfg['ari_url']['value'] ?? 'http://127.0.0.1:8088'); ?>"
                       placeholder="http://127.0.0.1:8088">
            </div>
            <div class="row">
                <div class="col-md-6">
                    <div class="form-group">
                        <label for="ari_username">ARI Username</label>
                        <input type="text" class="form-control" id="ari_username" name="ari_username"
                               value="<?php echo htmlspecialchars($cfg['ari_username']['value'] ?? ''); ?>">
                    </div>
                </div>
                <div class="col-md-6">
                    <div class="form-group">
                        <label for="ari_password">ARI Password</label>
                        <div class="input-group">
                            <input type="password" class="form-control" id="ari_password" name="ari_password"
                                   value="<?php echo htmlspecialchars($cfg['ari_password']['value'] ?? ''); ?>">
                            <span class="input-group-btn">
                                <button class="btn btn-default btn-toggle-password" type="button" data-target="ari_password">
                                    <i class="fa fa-eye"></i>
                                </button>
                            </span>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- GraphQL Credentials -->
    <div class="panel panel-default">
        <div class="panel-heading">
            <h3 class="panel-title">
                <i class="fa fa-cloud"></i> FreePBX GraphQL API Credentials
                <button type="button" class="btn btn-sm btn-info pull-right btn-auto-detect" data-type="graphql">
                    <i class="fa fa-magic"></i> Re-detect
                </button>
            </h3>
        </div>
        <div class="panel-body">
            <div class="alert alert-info">
                <i class="fa fa-info-circle"></i>
                These credentials are read from the FreePBX API module database (<code>rest_applications</code> table).
                Click "Re-detect" to refresh or edit manually below.
            </div>
            <div class="row">
                <div class="col-md-6">
                    <div class="form-group">
                        <label for="gql_url">GraphQL URL</label>
                        <input type="text" class="form-control" id="gql_url" name="gql_url"
                               value="<?php echo htmlspecialchars($cfg['gql_url']['value'] ?? ''); ?>"
                               placeholder="https://hostname:443/admin/api/api/gql">
                    </div>
                </div>
                <div class="col-md-6">
                    <div class="form-group">
                        <label for="gql_token_url">Token URL</label>
                        <input type="text" class="form-control" id="gql_token_url" name="gql_token_url"
                               value="<?php echo htmlspecialchars($cfg['gql_token_url']['value'] ?? ''); ?>"
                               placeholder="https://hostname:443/admin/api/api/token">
                    </div>
                </div>
            </div>
            <div class="row">
                <div class="col-md-6">
                    <div class="form-group">
                        <label for="gql_client_id">Client ID</label>
                        <div class="input-group">
                            <input type="password" class="form-control" id="gql_client_id" name="gql_client_id"
                                   value="<?php echo htmlspecialchars($cfg['gql_client_id']['value'] ?? ''); ?>">
                            <span class="input-group-btn">
                                <button class="btn btn-default btn-toggle-password" type="button" data-target="gql_client_id">
                                    <i class="fa fa-eye"></i>
                                </button>
                            </span>
                        </div>
                    </div>
                </div>
                <div class="col-md-6">
                    <div class="form-group">
                        <label for="gql_client_secret">Client Secret</label>
                        <div class="input-group">
                            <input type="password" class="form-control" id="gql_client_secret" name="gql_client_secret"
                                   value="<?php echo htmlspecialchars($cfg['gql_client_secret']['value'] ?? ''); ?>">
                            <span class="input-group-btn">
                                <button class="btn btn-default btn-toggle-password" type="button" data-target="gql_client_secret">
                                    <i class="fa fa-eye"></i>
                                </button>
                            </span>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Save Buttons -->
    <div class="row">
        <div class="col-md-12">
            <button type="submit" class="btn btn-primary btn-lg">
                <i class="fa fa-save"></i> Save Settings
            </button>
            <button type="button" class="btn btn-warning btn-lg" id="btn-save-and-restart" style="margin-left: 10px;">
                <i class="fa fa-refresh"></i> Save & Restart Service
            </button>
            <button type="button" class="btn btn-info btn-lg" id="btn-auto-detect-all" style="margin-left: 10px;">
                <i class="fa fa-magic"></i> Re-detect All Credentials
            </button>
        </div>
    </div>
</form>

<!-- Result display -->
<div id="settings-action-result" class="alert" style="margin-top: 15px; display: none;"></div>
