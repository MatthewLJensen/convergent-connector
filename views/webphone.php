<?php
/**
 * Convergent Dashboard - Web phone tab.
 *
 * Choose which extensions get a web phone device (97 + extension) for the
 * dashboard's browser phone. See WebPhone.php.
 */

if (!defined('FREEPBX_IS_AUTH')) { die('No direct script access allowed'); }

$wp = $convergent->webPhone();
$wpRows = [];
$wpPrereq = ['ws' => false, 'http_loopback' => null, 'http_bind' => '', 'ws_module' => null];
$wpError = '';
try {
    $wpRows = $wp->rows();
    $wpPrereq = $wp->prerequisites();
} catch (\Throwable $e) {
    $wpError = $e->getMessage();
}
$wpAction = '?display=convergentdashboard&tab=webphone';
$wpStates = [
    'none' => ['', ''],
    'pending' => ['label-warning', 'Waiting for Apply Config'],
    'active' => ['label-success', 'Active'],
    'conflict' => ['label-danger', 'Number in use'],
];
?>

<div class="panel panel-default">
    <div class="panel-heading">
        <h3 class="panel-title"><i class="fa fa-phone"></i> Web phone</h3>
    </div>
    <div class="panel-body">
        <p>
            The Convergent dashboard can be a phone in the browser. Each extension ticked here gets a
            WebRTC device numbered <strong>97 + the extension</strong> (97200 for 200). Calls to the
            extension ring it along with the desk phone, and calls from it show the extension's caller ID.
        </p>
        <p class="help-block">
            The browser only talks to the Convergent service on this PBX, which relays to Asterisk on
            127.0.0.1 and keeps the device's password to itself. No Asterisk port needs opening. In the
            dashboard, users also need the <em>Use web phone</em> permission. Emergency numbers can't be
            dialled from the web phone.
        </p>

        <?php if ($wpError !== ''): ?>
        <div class="alert alert-danger"><?php echo htmlspecialchars($wpError); ?></div>
        <?php endif; ?>

        <h4>Asterisk</h4>
        <ul class="list-unstyled">
            <li>
                <?php if ($wpPrereq['ws']): ?>
                    <i class="fa fa-check text-success"></i> PJSIP WebSocket (ws) transport is on.
                <?php else: ?>
                    <i class="fa fa-times text-danger"></i> PJSIP WebSocket (ws) transport is off.
                    The web phone needs it (Settings &gt; Asterisk SIP Settings &gt; SIP Settings [chan_pjsip] &gt; ws).
                    <form method="post" action="<?php echo htmlspecialchars($wpAction); ?>" style="display:inline">
                        <input type="hidden" name="action" value="enable_ws_transport">
                        <button type="submit" class="btn btn-default btn-xs">Turn it on</button>
                    </form>
                <?php endif; ?>
            </li>
            <?php if ($wpPrereq['ws_module'] === false): ?>
            <li><i class="fa fa-times text-danger"></i> Asterisk module res_pjsip_transport_websocket isn't running.</li>
            <?php endif; ?>
            <?php if ($wpPrereq['http_loopback'] === true): ?>
            <li><i class="fa fa-check text-success"></i> Asterisk's HTTP server listens on <?php echo htmlspecialchars($wpPrereq['http_bind']); ?> only.</li>
            <?php elseif ($wpPrereq['http_loopback'] === false): ?>
            <li>
                <i class="fa fa-exclamation-triangle text-warning"></i>
                Asterisk's HTTP server listens on <?php echo htmlspecialchars($wpPrereq['http_bind']); ?>.
                The web phone doesn't need that: keep ports 8088/8089 closed to the internet in the firewall.
            </li>
            <?php endif; ?>
        </ul>

        <form method="post" action="<?php echo htmlspecialchars($wpAction); ?>" id="convergent-webphone-form">
            <input type="hidden" name="action" value="save_web_phones">
            <input type="hidden" name="web_phones_present" value="1">
            <table class="table table-condensed table-striped">
                <thead>
                    <tr>
                        <th style="width: 6em">Web phone</th>
                        <th>Extension</th>
                        <th>Name</th>
                        <th>Device</th>
                        <th>Status</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($wpRows as $row):
                    $ours = in_array($row['state'], ['pending', 'active'], true);
                    $disabled = !$ours && ($row['state'] === 'conflict' || !$row['eligible'] || !empty($row['in_use']));
                    list($cls, $label) = $wpStates[$row['state']];
                ?>
                    <tr>
                        <td>
                            <input type="checkbox" name="web_phones[]" value="<?php echo htmlspecialchars($row['extension']); ?>"
                                   aria-label="Web phone for <?php echo htmlspecialchars($row['extension']); ?>"
                                   <?php echo $ours ? 'checked' : ''; ?> <?php echo $disabled ? 'disabled' : ''; ?>>
                        </td>
                        <td><?php echo htmlspecialchars($row['extension']); ?></td>
                        <td><?php echo htmlspecialchars($row['name']); ?></td>
                        <td><?php echo $row['state'] === 'none' ? '' : htmlspecialchars($row['device']); ?></td>
                        <td>
                            <?php if ($label !== ''): ?>
                                <span class="label <?php echo $cls; ?>"><?php echo htmlspecialchars($label); ?></span>
                            <?php endif; ?>
                            <?php if ($ours && !$row['ringing']): ?>
                                <span class="text-warning">Calls to <?php echo htmlspecialchars($row['extension']); ?> don't ring it; Save repairs this.</span>
                            <?php endif; ?>
                            <?php if ($row['note'] !== ''): ?>
                                <span class="text-muted"><?php echo htmlspecialchars($row['note']); ?></span>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                <?php if (empty($wpRows) && $wpError === ''): ?>
                    <tr><td colspan="5" class="text-muted">No extensions on this PBX.</td></tr>
                <?php endif; ?>
                </tbody>
            </table>
            <button type="submit" class="btn btn-primary">
                <i class="fa fa-save"></i> Save web phones
            </button>
            <span class="help-block" style="display:inline; margin-left: 10px;">
                Changes go live when you click Apply Config. Unticking removes the device.
            </span>
        </form>
    </div>
</div>
