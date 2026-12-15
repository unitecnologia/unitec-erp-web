@echo off
chcp 65001 >nul
set "ERP=C:\UNITECNOLOGIA_WEB"
set "PHP=%ERP%\tools\php\php.exe"
if not exist "%PHP%" (
  echo PHP nao encontrado: %PHP%
  pause
  exit /b 1
)
echo Simulacao (nada sera gravado)...
"%PHP%" "%~dp0reparar-vendas-migradas-scv.php" --erp="%ERP%"
echo.
pause
