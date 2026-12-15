@echo off
chcp 65001 >nul
set "ERP=C:\UNITECNOLOGIA_WEB"
set "PHP=%ERP%\tools\php\php.exe"
if not exist "%PHP%" (
  echo PHP nao encontrado: %PHP%
  pause
  exit /b 1
)
echo ATENCAO: vai gravar no banco do ERP (apenas origem scv sem venda_id).
echo Faca backup antes. Digite SIM para continuar:
set /p CONF=
if /I not "%CONF%"=="SIM" (
  echo Cancelado.
  pause
  exit /b 1
)
"%PHP%" "%~dp0reparar-vendas-migradas-scv.php" --erp="%ERP%" --aplicar --confirmar=SIM
echo.
pause
