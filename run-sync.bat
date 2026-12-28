@echo off
cd /d C:\laragon\www\trolleypoyapi
php artisan schedule:run > nul 2>&1