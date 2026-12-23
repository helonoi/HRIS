#!/usr/bin/env bash
# Hook PreToolUse untuk Claude Code (dipanggil dari .claude/settings.json).
# Menolak agent mengubah file yang hanya boleh diubah manusia.
# Exit 2 = tolak tool call dan kirim pesan ke Claude. Exit 0 = izinkan.

input=$(cat)

if command -v jq >/dev/null 2>&1; then
  f=$(printf '%s' "$input" | jq -r '.tool_input.file_path // .tool_input.notebook_path // empty')
elif command -v python3 >/dev/null 2>&1; then
  f=$(printf '%s' "$input" | python3 -c 'import json,sys; t=json.load(sys.stdin).get("tool_input",{}); print(t.get("file_path") or t.get("notebook_path") or "")')
else
  echo "DITOLAK: agent-guard.sh butuh jq atau python3 untuk memeriksa path file." >&2
  exit 2
fi

case "$f" in
  */database/data/regulasi/*|*/tests/Fixtures/payroll/*|*/.env*|.env*)
    echo "DITOLAK: $f dilindungi. Minta perubahan lewat issue untuk manusia." >&2
    exit 2
    ;;
esac

exit 0
