@echo off
chcp 65001 >nul
set "SLX_BAT_SELF=%~f0"
title ServLynx - Instalador do Drive Y: (Servidor Eco)
echo ==============================================================
echo   ServLynx - Instalador Rapido do Drive Y: (Servidor Eco)
echo   Conexao direta segura via Tailscale + SMB3
echo ==============================================================
echo.

set "SLX_HOST=servidor-eco"
set "SLX_SHARE=Servidor Eco"
set "SLX_LETTER=Y"
set "SLX_LABEL=ServLynx - Servidor Eco"

echo [1/4] Preparando Tailscale e verificando OpenVPN (se existir)...
powershell -NoProfile -ExecutionPolicy Bypass -Command "$c=[System.IO.File]::ReadAllText($env:SLX_BAT_SELF,[System.Text.Encoding]::UTF8);$s='#SLX_PS_'+'BEGIN#';$e='#SLX_PS_'+'END#';$i=$c.IndexOf($s)+$s.Length;$j=$c.IndexOf($e,$i);Invoke-Expression($c.Substring($i,$j-$i))"
if errorlevel 1 (
  echo.
  echo [Erro] Falha ao preparar a conexao segura Tailscale.
  if /i not "%SLX_NO_PAUSE%"=="1" pause
  exit /b 1
)

echo.
echo [2/4] Removendo eventual conector WebDAV antigo do Drive %SLX_LETTER%:...
taskkill /IM ServLynxLocalDav.exe /F >nul 2>&1
del /q "%LOCALAPPDATA%\ServLynxDrive\local_url_%SLX_LETTER%.txt" >nul 2>&1

echo.
echo [3/4] Identificacao do usuario (as permissoes de pasta vem direto do QNAP)
set "SLX_U="
set /p SLX_U=Digite seu usuario QNAP (ex: Edson, Saulo, Carlos): 
if "%SLX_U%"=="" (
  echo [Erro] Usuario obrigatorio.
  if /i not "%SLX_NO_PAUSE%"=="1" pause
  exit /b 1
)

set "SLX_TRY=0"
:TS_MOUNT_LOOP
set /a SLX_TRY+=1
echo.
echo Digite a senha do usuario [%SLX_U%] (mesma do portal ServLynx - nada aparece enquanto digita) e tecle Enter:
net use \\%SLX_HOST%\IPC$ /delete /y >nul 2>&1
cmdkey /delete:%SLX_HOST% >nul 2>&1
cmdkey /add:%SLX_HOST% /user:%SLX_HOST%\%SLX_U% /pass
net use %SLX_LETTER%: /delete /y >nul 2>&1
net use %SLX_LETTER%: "\\%SLX_HOST%\%SLX_SHARE%" /persistent:yes
if not errorlevel 1 goto MOUNT_OK
echo.
echo [Aviso] Senha incorreta ou usuario sem permissao em "%SLX_SHARE%".
if %SLX_TRY% LSS 3 goto TS_MOUNT_LOOP
echo [Erro] Nao foi possivel conectar apos 3 tentativas.
if /i not "%SLX_NO_PAUSE%"=="1" pause
exit /b 1

:MOUNT_OK
echo.
echo [4/4] Configurando nome no Explorer, atalho e reconexao automatica ao ligar o PC...
powershell -NoProfile -ExecutionPolicy Bypass -Command "$c=[System.IO.File]::ReadAllText($env:SLX_BAT_SELF,[System.Text.Encoding]::UTF8);$s='#SLX_PM_'+'BEGIN#';$e='#SLX_PM_'+'END#';$i=$c.IndexOf($s)+$s.Length;$j=$c.IndexOf($e,$i);Invoke-Expression($c.Substring($i,$j-$i))"
dir %SLX_LETTER%:\ >nul 2>&1
echo.
echo [OK] Drive %SLX_LETTER%: instalado com sucesso!
echo      Abre em Este Computador e em Abrir/Salvar do SolidWorks, Office e PDF.
echo      Suas permissoes de leitura/escrita/pastas bloqueadas ja estao ativas.
if /i not "%SLX_NO_OPEN_EXPLORER%"=="1" start "" explorer.exe %SLX_LETTER%:\
if /i not "%SLX_NO_PAUSE%"=="1" pause
exit /b 0

#SLX_PS_BEGIN#
$ErrorActionPreference = "Continue"
$ProgressPreference = "SilentlyContinue"
$tsHost = $env:SLX_HOST
$tsExe = "C:\Program Files\Tailscale\tailscale.exe"
$tsAuthKey = [string]$env:SLX_TS_AUTH_KEY

$ovpnFiles = Get-ChildItem -Path "C:\Users\*\OpenVPN\config\*.ovpn" -ErrorAction SilentlyContinue
foreach ($ov in $ovpnFiles) {
  try {
    $txt = Get-Content -LiteralPath $ov.FullName -Raw -Encoding UTF8
    if ($txt -match "(?m)^windows-driver\s+wintun\b") {
      $bak = $ov.FullName + ".bak-antes-tailscale"
      if (-not (Test-Path -LiteralPath $bak)) { Copy-Item -LiteralPath $ov.FullName -Destination $bak -Force }
      $newTxt = [regex]::Replace($txt, "(?m)^windows-driver\s+wintun\b", "windows-driver tap-windows6")
      [System.IO.File]::WriteAllText($ov.FullName, $newTxt, [System.Text.UTF8Encoding]::new($false))
      Write-Host "[OK] Perfil OpenVPN ajustado para conviver com o Tailscale: $($ov.Name)" -ForegroundColor Yellow
    }
  } catch {}
}

if (-not (Test-Path -LiteralPath $tsExe)) {
  Write-Host "Instalando Tailscale (confirme o aviso do Windows clicando em Sim)..." -ForegroundColor Cyan
  $inst = @'
$ErrorActionPreference = "SilentlyContinue"
$ProgressPreference = "SilentlyContinue"
$tsExe = "C:\Program Files\Tailscale\tailscale.exe"
if (-not (Test-Path -LiteralPath $tsExe)) {
  if (Get-Command winget -ErrorAction SilentlyContinue) {
    & winget install --id Tailscale.Tailscale -e --silent --accept-package-agreements --accept-source-agreements 2>&1 | Out-Null
  }
}
if (-not (Test-Path -LiteralPath $tsExe)) {
  $msi = Join-Path $env:TEMP "tailscale-setup-latest-amd64.msi"
  try { Invoke-WebRequest -UseBasicParsing -Uri "https://pkgs.tailscale.com/stable/tailscale-setup-latest-amd64.msi" -OutFile $msi -TimeoutSec 180 } catch {}
  if (Test-Path -LiteralPath $msi) {
    Start-Process msiexec.exe -Wait -ArgumentList "/i",("`"" + $msi + "`""),"/qn","/norestart" | Out-Null
    Remove-Item -LiteralPath $msi -Force -ErrorAction SilentlyContinue
  }
}
Start-Service Tailscale -ErrorAction SilentlyContinue
'@
  $instB64 = [Convert]::ToBase64String([System.Text.Encoding]::Unicode.GetBytes($inst))
  try {
    Start-Process powershell -Verb RunAs -Wait -ArgumentList "-NoProfile","-ExecutionPolicy","Bypass","-EncodedCommand",$instB64 | Out-Null
  } catch {
    Write-Host "[Erro] Permissao de administrador cancelada." -ForegroundColor Red; exit 1
  }
  for ($i = 0; $i -lt 30; $i++) {
    if (Test-Path -LiteralPath $tsExe) {
      $svc = Get-Service Tailscale -ErrorAction SilentlyContinue
      if ($svc -and $svc.Status -eq "Running") { break }
    }
    Start-Sleep -Seconds 2
  }
}

if (-not (Test-Path -LiteralPath $tsExe)) {
  Write-Host "[Erro] Nao foi possivel instalar o Tailscale. Verifique sua internet." -ForegroundColor Red
  exit 1
}

$getTsState = {
  try {
    $j = (& $tsExe status --json 2>$null) | ConvertFrom-Json
    return [string]$j.BackendState
  } catch { return "" }
}

$st = & $getTsState
if ($st -ne "Running") {
  if ($tsAuthKey) {
    Write-Host "Conectando este PC na rede segura ServLynx..." -ForegroundColor Cyan
    $upScript = "& `"$tsExe`" up `"--auth-key=$tsAuthKey`" --accept-dns=true --unattended --timeout=15s"
    $upB64 = [Convert]::ToBase64String([System.Text.Encoding]::Unicode.GetBytes($upScript))
    Start-Process powershell -Verb RunAs -WindowStyle Hidden -Wait -ArgumentList "-NoProfile","-ExecutionPolicy","Bypass","-EncodedCommand",$upB64 | Out-Null
  } else {
    Write-Host "Abrindo login do Tailscale no navegador - conclua o login e aguarde..." -ForegroundColor Yellow
    Start-Process -FilePath $tsExe -ArgumentList "up","--accept-dns=true" -NoNewWindow | Out-Null
  }
  $warnedAuth = $false
  for ($i = 0; $i -lt 120; $i++) {
    Start-Sleep -Seconds 5
    $st = & $getTsState
    if ($st -eq "Running") { break }
    if ($st -eq "NeedsMachineAuth" -and -not $warnedAuth) {
      Write-Host ""
      Write-Host ">>> AGUARDANDO APROVACAO DO ADMINISTRADOR <<<" -ForegroundColor Yellow
      Write-Host ("Peca ao administrador para aprovar o PC [" + $env:COMPUTERNAME + "] no painel do Tailscale.") -ForegroundColor Yellow
      Write-Host "Esta janela continua sozinha assim que for aprovado..." -ForegroundColor Yellow
      $warnedAuth = $true
    }
  }
}

if ((& $getTsState) -ne "Running") {
  Write-Host "[Erro] Tailscale nao conectou a tempo. Verifique a aprovacao do PC e tente novamente." -ForegroundColor Red
  exit 1
}

$okPort = $false
for ($i = 0; $i -lt 6; $i++) {
  try {
    $tc = New-Object System.Net.Sockets.TcpClient
    $ar = $tc.BeginConnect($tsHost, 445, $null, $null)
    if ($ar.AsyncWaitHandle.WaitOne(4000, $false) -and $tc.Connected) { $okPort = $true; $tc.Close(); break }
    $tc.Close()
  } catch {}
  Start-Sleep -Seconds 5
}
if (-not $okPort) {
  Write-Host ("[Erro] Servidor " + $tsHost + " nao respondeu na porta 445 via Tailscale.") -ForegroundColor Red
  exit 2
}
$global:LASTEXITCODE = 0
Write-Host ("[OK] Conexao direta segura com " + $tsHost + " pronta!") -ForegroundColor Green
#SLX_PS_END#

#SLX_PM_BEGIN#
$ErrorActionPreference = "SilentlyContinue"
$ltr = $env:SLX_LETTER
$tsHost = $env:SLX_HOST
$tsShare = $env:SLX_SHARE
$lbl = $env:SLX_LABEL
$shareUnc = "\\" + $tsHost + "\" + $tsShare
$keyPath = "HKCU:\Software\Microsoft\Windows\CurrentVersion\Explorer\MountPoints2\##" + $tsHost + "#" + $tsShare
New-Item -Path $keyPath -Force | Out-Null
Set-ItemProperty -Path $keyPath -Name "_LabelFromReg" -Value $lbl -Force | Out-Null

$dir = Join-Path $env:LOCALAPPDATA "ServLynxDrive"
New-Item -ItemType Directory -Path $dir -Force | Out-Null
$reCmd = Join-Path $dir ("reconectar_" + $ltr + ".cmd")
$lines = @(
  "@echo off",
  ("if exist " + $ltr + ":\ goto :eof"),
  "timeout /t 15 /nobreak >nul",
  ("net use " + $ltr + ": """ + $shareUnc + """ /persistent:yes >nul 2>&1")
)
[System.IO.File]::WriteAllLines($reCmd, $lines, [System.Text.Encoding]::ASCII)

$startVbs = Join-Path ([Environment]::GetFolderPath("Startup")) ("ServLynx_Drive_" + $ltr + ".vbs")
$vbsTxt = 'CreateObject("WScript.Shell").Run """' + $reCmd + '""", 0, False'
[System.IO.File]::WriteAllText($startVbs, $vbsTxt, [System.Text.Encoding]::ASCII)

$deskDir = [Environment]::GetFolderPath("Desktop")
$lnk = Join-Path $deskDir ($lbl + " (" + $ltr + ").lnk")
$ws = New-Object -ComObject WScript.Shell
$sc = $ws.CreateShortcut($lnk)
$sc.TargetPath = ($ltr + ":\")
$sc.Description = $lbl
$sc.IconLocation = "imageres.dll,-27"
$sc.Save()
#SLX_PM_END#
