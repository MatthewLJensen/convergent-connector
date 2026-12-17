<?php
/**
 * Convergent Dashboard - web phone devices.
 *
 * The dashboard's web phone (a WebRTC phone in the browser) registers as a
 * second device of the user's extension, numbered 97 + the extension (97200
 * for 200), the way FreePBX's own WebRTC module adds 99xxx devices for UCP.
 * Calling 200 then rings the desk phone and the browser together.
 *
 * The browser never connects to Asterisk and never holds this device's
 * password: it talks to the Convergent agent's WebSocket, which relays SIP to
 * Asterisk's own /ws on 127.0.0.1 and answers the digest challenge with the
 * secret it reads over AMI. So the device only needs PJSIP's ws transport,
 * and Asterisk's HTTP server can stay bound to 127.0.0.1.
 *
 * The PBX admin chooses which extensions get one (Web phone tab). Creating or
 * removing a device only writes FreePBX's tables: it goes live at the next
 * Apply Config, which stays the admin's choice. Nothing here reloads.
 */

namespace FreePBX\modules\Convergentdashboard;

class WebPhone
{
    /** The device number is this prefix + the extension. */
    const PREFIX = '97';

    /** convergent_config key: JSON list of extensions whose 97xxx device we made. */
    const CONFIG_KEY = 'web_phone_extensions';

    /** Description prefix on devices we create, shown in FreePBX's device lists. */
    const DESCRIPTION = 'Web phone';

    /** @var \FreePBX */
    private $freepbx;
    /** @var \PDO */
    private $db;
    /** @var callable(string): ?string */
    private $getConfig;
    /** @var callable(string, string): void */
    private $setConfig;

    public function __construct($freepbx, $getConfig, $setConfig)
    {
        $this->freepbx = $freepbx;
        $this->db = $freepbx->Database;
        $this->getConfig = $getConfig;
        $this->setConfig = $setConfig;
    }

    public static function deviceId($extension)
    {
        return self::PREFIX . $extension;
    }

    /** Extensions whose web phone device this module created. @return string[] */
    public function managedExtensions()
    {
        $raw = (string)(call_user_func($this->getConfig, self::CONFIG_KEY) ?? '');
        $list = json_decode($raw, true);
        if (!is_array($list)) {
            return [];
        }
        $out = [];
        foreach ($list as $ext) {
            if (is_string($ext) && self::validExtension($ext)) {
                $out[$ext] = true;
            }
        }
        return array_map('strval', array_keys($out));
    }

    private function setManagedExtensions(array $extensions)
    {
        $extensions = array_values(array_unique(array_map('strval', $extensions)));
        sort($extensions, SORT_NATURAL);
        call_user_func($this->setConfig, self::CONFIG_KEY, json_encode($extensions));
    }

    private static function validExtension($ext)
    {
        // Digits only: the device id is used in AstDB keys, dial strings and
        // PJSIP section names. 97 + up to 8 digits fits FreePBX's 20-char ids.
        return is_string($ext) && preg_match('/^[0-9]{1,8}$/', $ext) === 1;
    }

    /**
     * What the Web phone tab shows: every FreePBX user (extension) with a PJSIP
     * device, and the state of its web phone device.
     *
     * state: none | pending (made, not yet applied) | active | conflict
     *   (97xxx exists but this module didn't make it, so it is left alone)
     * ringing: whether calls to the extension ring the web phone too.
     *
     * @return array<int, array{extension:string,name:string,device:string,state:string,ringing:bool,note:string}>
     */
    public function rows()
    {
        $managed = array_flip($this->managedExtensions());
        $devices = [];
        foreach ($this->db->query("SELECT `id`, `tech`, `user`, `description` FROM `devices`")->fetchAll(\PDO::FETCH_ASSOC) as $d) {
            $devices[(string)$d['id']] = $d;
        }
        $live = $this->liveEndpoints();

        $rows = [];
        $users = $this->db->query("SELECT `extension`, `name` FROM `users` ORDER BY CAST(`extension` AS UNSIGNED), `extension`")->fetchAll(\PDO::FETCH_ASSOC);
        foreach ($users as $u) {
            $ext = (string)$u['extension'];
            if (!self::validExtension($ext)) {
                continue;
            }
            $primary = $devices[$ext] ?? null;
            $id = self::deviceId($ext);
            $existing = $devices[$id] ?? null;
            $note = '';
            $inUse = false;
            if (isset($managed[$ext]) && $existing) {
                $state = ($live !== null && !isset($live[$id])) ? 'pending' : 'active';
            } elseif ($existing) {
                $state = 'conflict';
                $note = "Device $id already exists and wasn't made here; it is left alone.";
            } else {
                $state = 'none';
                if (isset($managed[$ext])) {
                    $note = "Device $id was removed outside this page.";
                } elseif (!$primary || $primary['tech'] !== 'pjsip') {
                    $note = 'Needs a PJSIP extension.';
                } elseif ($this->numberInUse($id)) {
                    $inUse = true;
                    $note = "$id is already in use on this PBX.";
                }
            }
            $rows[] = [
                'extension' => $ext,
                'name' => (string)$u['name'],
                'device' => $id,
                'state' => $state,
                'ringing' => $existing ? $this->inRingList($ext, $id) : false,
                'note' => $note,
                'eligible' => $primary && $primary['tech'] === 'pjsip',
                'in_use' => $inUse,
            ];
        }
        return $rows;
    }

    /**
     * Endpoint names Asterisk has loaded, to tell "made" from "applied".
     * null when Asterisk can't be asked.
     *
     * @return array<string, true>|null
     */
    private function liveEndpoints()
    {
        try {
            $astman = $this->freepbx->astman;
            if (!$astman || !$astman->connected()) {
                return null;
            }
            $res = $astman->Command('pjsip show endpoints');
            $data = is_array($res) ? (string)($res['data'] ?? '') : '';
            $names = [];
            if (preg_match_all('/^\s*Endpoint:\s+([^\s\/]+)/m', $data, $m)) {
                foreach ($m[1] as $name) {
                    $names[$name] = true;
                }
            }
            return $names;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /** True when the number is taken by a user, device or anything FreePBX dials. */
    private function numberInUse($number)
    {
        $st = $this->db->prepare("SELECT 1 FROM `users` WHERE `extension` = ? UNION SELECT 1 FROM `devices` WHERE `id` = ?");
        $st->execute([$number, $number]);
        return (bool)$st->fetchColumn();
    }

    private function inRingList($ext, $id)
    {
        $astman = $this->freepbx->astman;
        if (!$astman || !$astman->connected()) {
            return false;
        }
        $list = explode('&', (string)$astman->database_get('AMPUSER', $ext . '/device'));
        return in_array($id, $list, true);
    }

    /**
     * Make the web phone devices match the ticked extensions: create the new
     * ones, remove the ones unticked. Only devices this module made are ever
     * removed. Returns [changed(bool), messages(string[]), errors(string[])].
     */
    public function save(array $ticked)
    {
        $want = [];
        $errors = [];
        foreach ($ticked as $ext) {
            $ext = trim((string)$ext);
            if (self::validExtension($ext)) {
                $want[$ext] = true;
            } elseif ($ext !== '') {
                $errors[] = "\"$ext\" isn't an extension number.";
            }
        }
        $managed = $this->managedExtensions();
        $keep = [];
        $messages = [];
        $changed = false;

        foreach ($managed as $ext) {
            $ext = (string)$ext;
            if (isset($want[$ext])) {
                $keep[] = $ext;
                continue;
            }
            try {
                $this->removeDevice($ext);
                $messages[] = 'Removed web phone ' . self::deviceId($ext) . '.';
                $changed = true;
            } catch (\Throwable $e) {
                $keep[] = $ext;
                $errors[] = 'Could not remove ' . self::deviceId($ext) . ': ' . $e->getMessage();
            }
        }
        $this->setManagedExtensions($keep);

        foreach (array_keys($want) as $ext) {
            $ext = (string)$ext; // PHP turns numeric array keys into ints
            if (in_array($ext, $keep, true)) {
                // Already ours: put it back in the ring list if an edit dropped it.
                if ($this->repairRingList($ext)) {
                    $messages[] = 'Calls to ' . $ext . ' ring web phone ' . self::deviceId($ext) . ' again.';
                }
                continue;
            }
            try {
                $this->createDevice($ext);
                $keep[] = $ext;
                $this->setManagedExtensions($keep);
                $messages[] = 'Created web phone ' . self::deviceId($ext) . '.';
                $changed = true;
            } catch (\Throwable $e) {
                $errors[] = 'Could not create a web phone for ' . $ext . ': ' . $e->getMessage();
            }
        }

        if ($changed) {
            needreload();
        }
        return [$changed, $messages, $errors];
    }

    /** Create 97<ext> for user <ext>. Throws with a reason the admin can act on. */
    public function createDevice($ext)
    {
        if (!self::validExtension($ext)) {
            throw new \RuntimeException('not an extension number');
        }
        $core = $this->freepbx->Core;
        $user = $core->getUser($ext);
        if (empty($user)) {
            throw new \RuntimeException("extension $ext doesn't exist");
        }
        $primary = $core->getDevice($ext);
        if (empty($primary) || ($primary['tech'] ?? '') !== 'pjsip') {
            throw new \RuntimeException("extension $ext isn't a PJSIP extension");
        }
        $id = self::deviceId($ext);
        if ($this->numberInUse($id)) {
            throw new \RuntimeException("$id is already in use on this PBX");
        }
        $certman = $this->freepbx->Certman;
        if (!$certman->pjsipDTLSAutoGenerateCertSupported()) {
            throw new \RuntimeException('this Asterisk is too old for WebRTC (DTLS auto-generated certificates)');
        }

        $name = (string)($user['name'] ?? '');
        $settings = $core->generateDefaultDeviceSettings('pjsip', $id, trim(self::DESCRIPTION . ' ' . $name));
        if (empty($settings)) {
            throw new \RuntimeException('FreePBX has no PJSIP driver');
        }
        $set = function ($key, $value) use (&$settings) {
            if (!isset($settings[$key]) || !is_array($settings[$key])) {
                $settings[$key] = [];
            }
            $settings[$key]['value'] = $value;
        };

        // The agent reads this secret over AMI; nothing else ever needs it.
        $set('secret', bin2hex(random_bytes(24)));
        $set('devicetype', 'fixed');
        $set('user', $ext);
        $set('callerid', ($name !== '' ? $name . ' ' : '') . '<' . $ext . '>');
        $set('context', !empty($primary['context']) ? $primary['context'] : 'from-internal');
        $set('accountcode', $primary['accountcode'] ?? '');
        $set('namedcallgroup', $primary['namedcallgroup'] ?? '');
        $set('namedpickupgroup', $primary['namedpickupgroup'] ?? '');
        $set('mailbox', '');

        // WebRTC, option by option rather than webrtc=yes: webrtc=yes forces
        // dtls_setup=actpass, Asterisk then takes the DTLS client role, and it
        // can't reach Chrome's mDNS (.local) host candidate, so there is no
        // audio. With passive, Chrome connects to Asterisk instead.
        $set('webrtc', 'no');
        $set('avpf', 'yes');
        $set('icesupport', 'yes');
        $set('media_use_received_transport', 'yes');
        $set('rtcp_mux', 'yes');
        $set('bundle', 'yes');
        $set('media_encryption', 'dtls');
        $set('media_encryption_optimistic', 'no');
        $set('direct_media', 'no');
        $set('timers', 'no');
        $set('max_audio_streams', '1');
        $set('max_video_streams', '1');
        // G.722 and G.711, not Opus: with Opus, Asterisk offers DTMF only at
        // 8000 Hz, which Chrome won't pair with Opus, so the keypad stops working.
        $set('disallow', 'all');
        $set('allow', 'g722&ulaw');
        $set('dtmfmode', 'rfc4733');
        // A closed laptop never sends BYE: end calls whose media stopped.
        $set('rtp_timeout', '60');
        $set('rtp_timeout_hold', '600');
        // A few tabs may register at once; the agent allows one per user.
        $set('max_contacts', '3');
        $set('remove_existing', 'yes');

        $core->addDevice($id, 'pjsip', $settings);
        $certman->addDTLSOptions($id, [
            'auto_generate_cert' => 1,
            'verify' => 'fingerprint',
            'setup' => 'passive',
            'rekey' => '0',
        ]);
        $this->repairRingList($ext);
    }

    /** Remove 97<ext>, only when this module made it. */
    public function removeDevice($ext)
    {
        if (!in_array($ext, $this->managedExtensions(), true)) {
            return;
        }
        $id = self::deviceId($ext);
        $core = $this->freepbx->Core;
        $dev = $core->getDevice($id);
        if (!empty($dev)) {
            // Belt and braces: never delete a device that isn't a web phone of this user.
            if ((string)($dev['user'] ?? '') !== (string)$ext) {
                throw new \RuntimeException("$id now belongs to " . ($dev['user'] ?? 'nobody') . ', not ' . $ext);
            }
            $core->delDevice($id);
            // Core's delDevice leaves DEVICE/<id>/tech behind.
            $astman = $this->freepbx->astman;
            if ($astman && $astman->connected()) {
                $astman->database_del('DEVICE', $id . '/tech');
            }
        }
        $this->freepbx->Certman->removeDTLSOptions($id);
    }

    /**
     * Calls to <ext> ring every device in AMPUSER/<ext>/device. FreePBX adds a
     * fixed device there when it's created, and editing the extension in the
     * GUI keeps it, but recreating the extension (delete and add, as GraphQL's
     * updateExtension does) resets the list to the extension alone. Put the
     * web phone back. Returns true when it had to.
     */
    public function repairRingList($ext)
    {
        $astman = $this->freepbx->astman;
        if (!$astman || !$astman->connected()) {
            return false;
        }
        $id = self::deviceId($ext);
        $dev = $this->freepbx->Core->getDevice($id);
        if (empty($dev) || (string)($dev['user'] ?? '') !== (string)$ext) {
            return false;
        }
        $current = (string)$astman->database_get('AMPUSER', $ext . '/device');
        $list = $current === '' ? [] : explode('&', $current);
        if (in_array($id, $list, true)) {
            return false;
        }
        $list[] = $id;
        $astman->database_put('AMPUSER', $ext . '/device', implode('&', $list));
        $astman->database_put('DEVICE', $id . '/user', $ext);
        return true;
    }

    /** Repair every managed device's ring list (called at Apply Config). */
    public function repairAll()
    {
        foreach ($this->managedExtensions() as $ext) {
            try {
                $this->repairRingList($ext);
            } catch (\Throwable $e) {
                // Never break Apply Config over this.
            }
        }
    }

    /** Core's delUser hook: the extension is gone, so is its web phone. */
    public function onDelUser($ext, $editmode)
    {
        if ($editmode) {
            return; // the GUI's edit deletes and re-adds; the device stays
        }
        $ext = (string)$ext;
        if (!in_array($ext, $this->managedExtensions(), true)) {
            return;
        }
        $this->removeDevice($ext);
        $this->setManagedExtensions(array_diff($this->managedExtensions(), [$ext]));
    }

    /**
     * What the web phone needs from Asterisk, for the tab's checklist.
     *
     * @return array{ws:bool, http_loopback:?bool, http_bind:string, ws_module:?bool}
     */
    public function prerequisites()
    {
        $binds = [];
        try {
            $binds = $this->freepbx->Sipsettings->getConfig('binds');
        } catch (\Throwable $e) {
        }
        $ws = false;
        foreach ((is_array($binds) ? ($binds['ws'] ?? []) : []) as $state) {
            if ($state === 'on') {
                $ws = true;
            }
        }

        $bind = '';
        $loopback = null;
        $wsModule = null;
        try {
            $astman = $this->freepbx->astman;
            if ($astman && $astman->connected()) {
                $res = $astman->Command('http show status');
                $data = is_array($res) ? (string)($res['data'] ?? '') : '';
                if (preg_match('/Server Enabled and Bound to (\S+)/', $data, $m)) {
                    $bind = $m[1];
                    $loopback = (bool)preg_match('/^(127\.|\[::1\]|::1)/', $bind);
                }
                $mod = $astman->Command('module show like res_pjsip_transport_websocket');
                $mdata = is_array($mod) ? (string)($mod['data'] ?? '') : '';
                $wsModule = (bool)preg_match('/res_pjsip_transport_websocket\.so.*Running/', $mdata);
            }
        } catch (\Throwable $e) {
        }
        return ['ws' => $ws, 'http_loopback' => $loopback, 'http_bind' => $bind, 'ws_module' => $wsModule];
    }

    /**
     * Turn on PJSIP's ws transport (SIP Settings > chan_pjsip > ws on 0.0.0.0),
     * the same setting the GUI writes. Applied at the next Apply Config.
     */
    public function enableWsTransport()
    {
        $ss = $this->freepbx->Sipsettings;
        $binds = $ss->getConfig('binds');
        $binds = is_array($binds) ? $binds : [];
        if (($binds['ws']['0.0.0.0'] ?? '') === 'on') {
            return false;
        }
        $binds['ws']['0.0.0.0'] = 'on';
        $ss->setConfig('binds', $binds);
        needreload();
        return true;
    }
}
