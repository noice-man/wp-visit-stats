@echo off
setlocal
cd /d "%~dp0"
set "EXPORT=%~1"
if not defined EXPORT set /p "EXPORT=Enter full path to export ZIP (without quotes): "
if not defined EXPORT exit /b 2
set "ENGINE=%~2"
if not defined ENGINE set "ENGINE=mariadb"
if /I "%ENGINE%"=="mysql" goto run
if /I "%ENGINE%"=="mariadb" goto run
echo Use mysql or mariadb
exit /b 2
:run
set "OUT=convertico-%ENGINE%-%RANDOM%-%RANDOM%.json"
py -3 benchmark\tests\performance\private-benchmark.py "%EXPORT%" --engine "%ENGINE%" --output "%OUT%"
exit /b %ERRORLEVEL%
