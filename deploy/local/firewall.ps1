# 以管理员身份运行
$tcpPorts = @(8080, 21115, 21116, 21117)
foreach ($p in $tcpPorts) {
    New-NetFirewallRule -DisplayName "CortenDesk TCP $p" -Direction Inbound -Protocol TCP -LocalPort $p -Action Allow -ErrorAction SilentlyContinue
}
New-NetFirewallRule -DisplayName "CortenDesk UDP 21116" -Direction Inbound -Protocol UDP -LocalPort 21116 -Action Allow -ErrorAction SilentlyContinue
Get-NetFirewallRule -DisplayName "CortenDesk*" | Select-Object DisplayName,Enabled,Direction,Action | Format-Table -AutoSize
