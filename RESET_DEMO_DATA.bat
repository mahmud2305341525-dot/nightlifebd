@echo off
title NightLifeBD - Reset Demo Data
echo ===================================================
echo     NightLifeBD - Reset Demo State
echo ===================================================
echo.
cd /d "%~dp0"
if exist "nightlifebd-main" cd nightlifebd-main
if exist "nightlifebd\" cd nightlifebd
if exist "nightlifebd\" cd nightlifebd
if exist "database\database.sqlite" echo [OK] Using SQLite database at database\database.sqlite
php artisan demo:reset --yes
php artisan db:seed --class=AdminSeeder --force
echo.
echo Demo reset complete!
pause

