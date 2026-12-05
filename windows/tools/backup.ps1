# SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
# SPDX-License-Identifier: GPL-3.0-or-later

# Start menu: "Back Up Field Day Commander". Makes a backup while the server
# keeps running, then offers to show it in File Explorer.

. "$PSScriptRoot\common.ps1"

Assert-Administrator $PSCommandPath

$result = Invoke-ArtisanJson 'Backing up Field Day Commander...' @('backup:create', '--json')

if (-not $result.ok) {
    Show-Message "The backup could not be saved.`n`n$($result.error)" 'Error' | Out-Null
    exit 1
}

# A server set up from a hosting check-out file: this backup is the file
# that brings the club back to its hosted site.
$hosted = if ($result.has_checkout) {
    "You can use this backup to reopen your hosted site with your event data. Upload it under Bring your club back on the Local server page of your club management portal.`n`n"
} else {
    ''
}

$answer = Show-Message (
    "Backup saved:`n`n$(Split-Path -Leaf $result.path)`n`n" +
    $hosted +
    "Copy this file to a USB stick or another computer in case this computer fails.`n`n" +
    "Show it in File Explorer now?"
) 'Information' 'YesNo'

if ($answer -eq 'Yes') {
    Start-Process -FilePath 'explorer.exe' -ArgumentList "/select,`"$($result.path)`""
}
