# 以管理员身份运行
$tcpPorts = @(8080, 21115, 21116, 21117)
foreach ($p in $tcpPorts) {
    New-NetFirewallRule -DisplayName "OurDesk TCP $p" -Direction Inbound -Protocol TCP -LocalPort $p -Action Allow -ErrorAction SilentlyContinue
}
New-NetFirewallRule -DisplayName "OurDesk UDP 21116" -Direction Inbound -Protocol UDP -LocalPort 21116 -Action Allow -ErrorAction SilentlyContinue
Get-NetFirewallRule -DisplayName "OurDesk*" | Select-Object DisplayName,Enabled,Direction,Action | Format-Table -AutoSize
