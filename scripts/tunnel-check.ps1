<#
.SYNOPSIS
    Checks that the database tunnel reaches PostgreSQL, without a database client or a password.

.DESCRIPTION
    Sends a PostgreSQL SSLRequest packet through the tunnel. Only a PostgreSQL
    server answers it, with 'S' or 'N', so a reply proves the whole path works:
    this PC, SSH forwarding on the host, and PostgreSQL on 127.0.0.200:5432.
    It sends no credentials and changes nothing.

.EXAMPLE
    powershell -ExecutionPolicy Bypass -File scripts\tunnel-check.ps1
#>
[CmdletBinding()]
param(
    [int] $LocalPort = 5433
)

try {
    $client = New-Object System.Net.Sockets.TcpClient('127.0.0.1', $LocalPort)
} catch {
    Write-Host "FAIL: nothing is listening on 127.0.0.1:$LocalPort. Start scripts\tunnel.ps1 first."
    exit 1
}

try {
    $stream = $client.GetStream()
    $stream.ReadTimeout = 10000
    # SSLRequest: message length 8, request code 80877103 (0x04D2162F).
    [byte[]] $sslRequest = 0, 0, 0, 8, 4, 210, 22, 47
    $stream.Write($sslRequest, 0, $sslRequest.Length)
    $reply = $stream.ReadByte()
} catch {
    $reply = -1
} finally {
    $client.Close()
}

if ($reply -eq 83 -or $reply -eq 78) {
    Write-Host "OK: PostgreSQL answered through the tunnel (SSL offered: $([char] $reply))."
    exit 0
}

Write-Host 'FAIL: the tunnel is open on this PC, but PostgreSQL did not answer.'
Write-Host 'Check the tunnel window. "administratively prohibited" means the host blocks SSH port forwarding.'
exit 1
