# Convergent Dashboard Server - FreePBX Module

A FreePBX 17 module for managing and monitoring the Convergent Dashboard Server.

## Features

- **Service Status Monitoring**: View real-time status of the Convergent Dashboard server
- **Prerequisites Check**: Automatically verifies Node.js, ts-node, and server code are installed
- **Automated Service Setup**: Creates systemd service file and sudoers configuration
- **Service Controls**: Start, stop, restart, enable, and disable the service
- **Configuration Management**: Configure all server settings from within FreePBX
- **Automatic Credential Detection**: Automatically reads ARI, AMI, and GraphQL credentials from FreePBX/Asterisk
- **Manual Credential Override**: Optionally override auto-detected credentials with manual values
- **Log Viewing**: View service logs directly from the FreePBX interface

## Installation

```bash
git clone https://github.com/MatthewLJensen/convergent-connector \
    /var/www/html/admin/modules/convergentdashboard
chown -R asterisk:asterisk /var/www/html/admin/modules/convergentdashboard
fwconsole ma install convergentdashboard
fwconsole convergent trust-key   # once per system: no "unsigned module" warning
fwconsole reload
```

### Signed releases

`main` and every release tag are signed with the Convergent release key, fingerprint
`E40F A5E8 A108 D1B8 2640 8E0D B63E 9EEE E8CD A76F`. OpenProv uses the same key.
FreePBX warns about modules that aren't signed by Sangoma. `fwconsole convergent trust-key`,
run as root, tells it to trust this key instead (`--status` to check, `--remove` to undo).
Skip it and the module still works, with the warning. [SIGNING.md](SIGNING.md) covers
what it changes and how releases are signed.

## Upgrading

The easiest path is the **"Check for Updates" → "Install"** button on the Status
tab, which downloads the latest GitHub release, overlays the files, and registers
the new version for you.

To upgrade manually from a shell:

```bash
cd /var/www/html/admin/modules/convergentdashboard
git pull origin main
fwconsole ma install convergentdashboard --force
fwconsole reload
```

> **Note:** `fwconsole ma install convergentdashboard` is required after changing
> the files. FreePBX tracks the installed version in its database; if the on-disk
> `module.xml` version is newer than the recorded one, the module is flagged
> "Pending Upgrade" and disabled until `install` (or a Module Admin upgrade)
> registers the new version. A bare `git pull` + `fwconsole reload` is not enough.
> (`ma install <module>` runs the local files already on disk — it does not
> download from a repo.)

## Configuration

### Prerequisites

The module will check for the following prerequisites in the **Status** tab:

1. **Server Code**: The Convergent Dashboard server must be installed at `/opt/convergent-server`
2. **Node.js**: Node.js runtime (install with `dnf install nodejs`)
3. **ts-node**: TypeScript execution engine (install with `npm install -g ts-node typescript`)

### Automated Setup

Once prerequisites are installed, click the **"Setup Service"** button to:
- Create the systemd service file at `/etc/systemd/system/convergent-monitoring.service`
- Create sudoers configuration at `/etc/sudoers.d/convergent`
- Reload the systemd daemon

If the web server doesn't have sudo access, the module will provide copy/paste commands to run as root.

### Settings

Navigate to **Admin > Convergent Dashboard** in FreePBX:

#### Core Settings
- **API Key**: Your Convergent Dashboard API key for authentication
- **WebSocket Port**: The port for client WebSocket connections (default: `18443`)
- **Audio Port Range**: Internal port range for Asterisk audio streaming (default: `9000-10000`)
- **Speech Language**: BCP-47 language code for transcription (`en-US`, `fr-CA`, etc.)

#### Outbound Fax Trunks (module 1.0.9, agent 0.13.0)
- Tick the PJSIP trunks faxes may use and put them in order (drag, or the arrows).
  A fax goes out on the first one. If that trunk can't place the call (missing,
  offline, network trouble, or the carrier rejects it), the next one is tried.
  A busy or unanswered number, or one that doesn't exist, is final.
- PJSIP endpoints that aren't FreePBX trunks can be typed in.
- Nothing ticked: `Bandwidth_Cloud`, as before. Saved as `fax_trunks`; the
  running service picks it up on save (SIGHUP), no restart needed.

#### AMI Credentials (auto-detected from manager.conf)
- **AMI Host**: Asterisk Manager Interface host
- **AMI Port**: Asterisk Manager Interface port
- **AMI Username**: Manager username
- **AMI Password**: Manager password

#### ARI Credentials (auto-detected from ari.conf and http.conf)
- **ARI URL**: Asterisk REST Interface URL
- **ARI Username**: ARI username
- **ARI Password**: ARI password

#### GraphQL Credentials (auto-detected from FreePBX database)
- **GraphQL URL**: FreePBX GraphQL API endpoint
- **Token URL**: FreePBX OAuth token endpoint
- **Client ID**: API application client ID
- **Client Secret**: API application client secret

### Web phone

The dashboard's web phone (a WebRTC phone in the browser) registers as a second
device of the user's extension, numbered **97 + the extension** (97200 for 200).
The **Web phone** tab lists the extensions: tick the ones that get one, Save,
then **Apply Config**. The module never reloads FreePBX itself. Unticking removes
the device; deleting the extension removes it too.

- Calls to the extension ring the web phone with the desk phone, and calls from
  it show the extension's caller ID (FreePBX maps the device to its user).
- Asterisk needs the PJSIP **ws** transport (the tab can turn it on). The browser
  never connects to Asterisk: the Convergent service relays to `/ws` on
  127.0.0.1 and keeps the device's random password, so keep 8088/8089 closed to
  the internet.
- Devices: DTLS-SRTP with `dtls_setup=passive` (not `webrtc=yes`, which makes
  Asterisk the DTLS client and fails against Chrome's mDNS addresses), ICE, AVPF,
  rtcp-mux, bundle, G.722 + G.711, RFC 4733 DTMF, RTP timeouts 60 s / 600 s on hold.
- Only devices this module made are ever changed or removed. Recreating an
  extension (delete and add) drops the web phone from its ring list; the next
  Apply Config puts it back.
- Dashboard users also need the **Use web phone** permission. Emergency numbers
  can't be dialled from the web phone.

## Manual Service Setup (Alternative)

If automated setup doesn't work, create the files manually:

### Systemd Service

Create `/etc/systemd/system/convergent-monitoring.service`:

```ini
[Unit]
Description=Convergent Dashboard Server
After=network.target asterisk.service
Wants=asterisk.service

[Service]
Type=simple
User=asterisk
Group=asterisk
WorkingDirectory=/opt/convergent-server
ExecStart=/usr/bin/ts-node --esm /opt/convergent-server/bin/convergent-monitoring.ts
Restart=on-failure
RestartSec=10
StandardOutput=journal
StandardError=journal
Environment=NODE_ENV=production

[Install]
WantedBy=multi-user.target
```

### Sudoers Configuration

Create `/etc/sudoers.d/convergent`:

```
asterisk ALL=(ALL) NOPASSWD: /bin/systemctl start convergent-monitoring
asterisk ALL=(ALL) NOPASSWD: /bin/systemctl stop convergent-monitoring
asterisk ALL=(ALL) NOPASSWD: /bin/systemctl restart convergent-monitoring
asterisk ALL=(ALL) NOPASSWD: /bin/systemctl enable convergent-monitoring
asterisk ALL=(ALL) NOPASSWD: /bin/systemctl disable convergent-monitoring
asterisk ALL=(ALL) NOPASSWD: /bin/systemctl daemon-reload
```

Then reload and start:

```bash
chmod 644 /etc/systemd/system/convergent-monitoring.service
chmod 440 /etc/sudoers.d/convergent
systemctl daemon-reload
systemctl enable convergent-monitoring
systemctl start convergent-monitoring
```

## Troubleshooting

### Service won't start
1. Check the logs: Go to **Logs** tab and view journal output
2. Verify Node.js and ts-node are installed and in PATH
3. Check the server code exists at `/opt/convergent-server`

### Credentials not detected
1. Verify ARI is configured in `/etc/asterisk/ari.conf`
2. Verify AMI is configured in `/etc/asterisk/manager.conf`
3. For GraphQL, create an API application named "convergent" in FreePBX Admin > API

### Permission errors
1. Ensure the module has correct ownership: `chown -R asterisk:asterisk /var/www/html/admin/modules/convergentdashboard`
2. Verify sudoers configuration exists at `/etc/sudoers.d/convergent`

### Setup button doesn't work
If the "Setup Service" button fails, run the provided commands manually as root. The module will display the exact commands needed.

## Requirements

- FreePBX 17.0+
- Node.js 16+
- ts-node and typescript
- Asterisk with ARI and AMI enabled

## Support

For issues and feature requests, contact Convergent Communications.
