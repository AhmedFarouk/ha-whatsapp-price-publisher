@echo off
setlocal
cd /d "%~dp0"
where dotnet >nul 2>&1 || (echo .NET 8 SDK is required.& exit /b 1)
dotnet publish HA.Desktop.csproj -c Release -p:PublishProfile=WindowsX64 -p:UpdateSignerSHA256=%HA_SIGNER_SHA256% -o publish
if errorlevel 1 exit /b 1
if not exist publish\HA.Desktop.exe exit /b 1
copy /y publish\HA.Desktop.exe HA_WhatsApp_3.3.7_Win_x64.exe >nul
exit /b %errorlevel%
