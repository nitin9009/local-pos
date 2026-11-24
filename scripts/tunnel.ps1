<#
.SYNOPSIS
    Opens an SSH tunnel from this PC to the hosted PostgreSQL.

.DESCRIPTION
    PostgreSQL on the server listens only on 127.0.0.200:5432, which is local to
    the server. This forwards 127.0.0.1:<LocalPort> on this PC to it over SSH.
    The local end binds to 127.0.0.1 only, so the tunnel is not reachable from
    the rest of your network.

    Keep this window open while you work. Press Ctrl+C to close the tunnel.
    Check it from another window with scripts\tunnel-check.ps1.

    Settings can come from parameters or from user environment variables:
      LOCALPOS_SSH_PORT  SSH port of the server (required; not stored in the repo)
      LOCALPOS_SSH_KEY   Path to your private key (optional)
      LOCALPOS_SSH_USER  Defaults to adaptiv1
      LOCALPOS_SSH_HOST  Defaults to s1376.use1.mysecurecloudhost.com

.EXAMPLE
    powershell -ExecutionPolicy Bypass -File scripts\tunnel.ps1 -SshPort 2222

.EXAMPLE
    powershell -ExecutionPolicy Bypass -File scripts\tunnel.ps1 -SshPort 2222 -IdentityFile $HOME\.ssh\localpos_ed25519
#>
[CmdletBinding()]
param(
    [int] $SshPort = [int] $env:LOCALPOS_SSH_PORT,
    [int] $LocalPort = 5433,
    [string] $SshUser = $(if ($env:LOCALPOS_SSH_USER) { $env:LOCALPOS_SSH_USER } else { 'adaptiv1' }),
    [string] $SshHost = $(if ($env:LOCALPOS_SSH_HOST) { $env:LOCALPOS_SSH_HOST } else { 's1376.use1.mysecurecloudhost.com' }),
    [string] $IdentityFile = $env:LOCALPOS_SSH_KEY
)

$ErrorActionPreference = 'Stop'

if ($SshPort -le 0) {
    Write-Error 'SSH port missing. Pass -SshPort <port> or set the LOCALPOS_SSH_PORT environment variable.'
}

if (-not (Get-Command ssh -ErrorAction SilentlyContinue)) {
    Write-Error 'ssh not found. Install the Windows "OpenSSH Client" optional feature.'
}

$listening = Get-NetTCPConnection -LocalPort $LocalPort -State Listen -ErrorAction SilentlyContinue
if ($listening) {
    Write-Error "Local port $LocalPort is already in use (a tunnel may already be open). Close it or pass -LocalPort <other>."
}

$sshArgs = @(
    '-N',
    '-L', "127.0.0.1:${LocalPort}:127.0.0.200:5432",
    '-p', "$SshPort",
    '-o', 'ExitOnForwardFailure=yes',
    '-o', 'ServerAliveInterval=30',
    '-o', 'ServerAliveCountMax=3'
)
if ($IdentityFile) {
    $sshArgs += @('-i', $IdentityFile)
}
$sshArgs += "$SshUser@$SshHost"

Write-Host "Tunnel: 127.0.0.1:$LocalPort -> $SshHost (127.0.0.200:5432). Press Ctrl+C to close."
& ssh @sshArgs
exit $LASTEXITCODE
