' Chay ensure-bot.ps1 an (khong nhay cua so PowerShell moi 5 phut).
Dim dir
dir = CreateObject("Scripting.FileSystemObject").GetParentFolderName(WScript.ScriptFullName)
CreateObject("WScript.Shell").Run "powershell.exe -NoProfile -ExecutionPolicy Bypass -File """ & dir & "\ensure-bot.ps1""", 0, False
