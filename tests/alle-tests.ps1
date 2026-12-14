# Führt alle Testskripte (tests/test_*.php) über "studio wp eval-file" aus und fasst die Ergebnisse zusammen.
# Aufruf aus PowerShell:  .\tests\alle-tests.ps1  [-Muster 'test_sync*.php']
# Rückgabewert 0 = alles in Ordnung, 1 = mindestens ein Fehler.
param( [string] $Muster = 'test_*.php' )

$site = Resolve-Path ( Join-Path $PSScriptRoot '..\..\..\..' )
Push-Location $site
try {
	$probleme = 0
	$summe    = 0
	foreach ( $datei in Get-ChildItem $PSScriptRoot -Filter $Muster | Sort-Object Name ) {
		$ausgabe  = ( studio wp eval-file $datei.FullName 2>&1 | Out-String )
		$ok       = ( [regex]::Matches( $ausgabe, '(?m)^OK ' ) ).Count
		$fehler   = ( [regex]::Matches( $ausgabe, '(?m)^FEHLER ' ) ).Count
		$php      = ( [regex]::Matches( $ausgabe, '(?i)(Fatal error|Warning:|Notice:|Deprecated:|Uncaught|^Abbruch:)' ) ).Count
		$leer     = [int] ( $ok -eq 0 )
		$probleme += $fehler + $php + $leer
		$summe    += $ok
		'{0,-28} OK {1,3}  FEHLER {2,3}  PHP {3,2}' -f $datei.Name, $ok, $fehler, $php
		( $ausgabe -split "`n" | Where-Object { $_ -match '^(FEHLER |Abbruch:)|Fatal|Warning:|Notice:|Deprecated:|Uncaught' } | Select-Object -First 15 ) | ForEach-Object { "    $($_.Trim())" }
	}
	"Prüfungen OK: $summe, Probleme: $probleme"
	if ( $probleme -gt 0 ) { exit 1 }
} finally {
	Pop-Location
}
