@echo off
cd /d "%~dp0"
echo ==============================================================
echo   ServLynx - Atualizar Agente no QNAP (192.168.15.44)
echo   Habilita compactacao/extracao nativa (.zip/.rar/.7z/.tar.gz)
echo ==============================================================
python deploy_qnap.py
pause
