$ErrorActionPreference='Stop'
$base='http://simad.test'
$r1=Invoke-WebRequest -Uri "$base/login.php" -SessionVariable s -UseBasicParsing
$csrf=[regex]::Match($r1.Content,'name="csrf_token" value="([^"]+)"').Groups[1].Value
$body=@{username='5436757658200002';password='sultanfattah26';csrf_token=$csrf;login='1'}
$r2=Invoke-WebRequest -Uri "$base/login.php" -Method POST -Body $body -WebSession $s -UseBasicParsing -MaximumRedirection 5
$post=@{aksi='generate';jenis_perangkat='Modul Ajar';kurikulum='CP_PAI_9941';id_mapel='5';id_kelas='6';semester='Semester 2';tahun_ajaran='2025/2026';topik='';sub_topik='';materi='Bab 1: Sunan Kalijaga, Bab 2: Sunan Gresik dan Sunan Ampel'}
$r3=Invoke-WebRequest -Uri "$base/guru/ajax_generate_perangkat.php" -Method POST -Body $post -WebSession $s -UseBasicParsing -TimeoutSec 280
$j=$r3.Content|ConvertFrom-Json
$doc=$j.dokumen.isi_dokumen
Write-Output "ok=$($j.ok) msg=$($j.msg) len=$($doc.Length)"
Write-Output "WaliSanga=$([regex]::Matches($doc,'Wali Sanga').Count) KMA1503=$([regex]::Matches($doc,'KMA 1503').Count) KBC=$([regex]::Matches($doc,'KBC').Count)"
Write-Output "catatan=$($j.catatan)"
