@echo off
setlocal
cd /d "%~dp0"
title Tikinti layiheleri

rem Herd keeps PHP in its own folder, which is not always on the PATH.
set "PHP="
for %%v in (83 84 85) do if not defined PHP if exist "%USERPROFILE%\.config\herd\bin\php%%v\php.exe" set "PHP=%USERPROFILE%\.config\herd\bin\php%%v\php.exe"
if not defined PHP for /f "delims=" %%p in ('where php 2^>nul') do if not defined PHP set "PHP=%%p"
if not defined PHP (
  echo.
  echo PHP was not found. Install Laravel Herd: https://herd.laravel.com/windows
  echo Then close this window and run start.bat again.
  pause
  exit /b 1
)
rem A damaged Herd must not stop the system: its own additions to PHP are not needed here.
set "OPTIONS=-d auto_prepend_file=none -d display_startup_errors=0"

call "%PHP%" %OPTIONS% check.php
if errorlevel 1 (
  pause
  exit /b 1
)

if not exist vendor\autoload.php (
  echo.
  echo The packages are missing. Run "composer install" in this folder, then run start.bat again.
  pause
  exit /b 1
)

if not exist .env (
  copy .env.example .env >nul
  call "%PHP%" %OPTIONS% artisan key:generate --force
)
if not exist database\database.sqlite type nul > database\database.sqlite
call "%PHP%" %OPTIONS% artisan migrate --force
if errorlevel 1 (
  pause
  exit /b 1
)

echo.
echo Open in the browser: http://127.0.0.1:8000
echo To stop the system, close this window.
echo.
start "" http://127.0.0.1:8000
cd public
call "%PHP%" %OPTIONS% -d upload_max_filesize=50M -d post_max_size=128M -d max_input_vars=20000 -d memory_limit=512M -S 127.0.0.1:8000 ..\vendor\laravel\framework\src\Illuminate\Foundation\resources\server.php
pause
