#!/usr/bin/env bash
# Génère le code d'accès du chat Mew (à lancer par Matéo dans SON terminal, jamais par un agent).
# Affiche le code une seule fois (à saisir dans le chat sur chaque appareil, à garder dans un
# gestionnaire de mots de passe) et écrit seulement son empreinte sha256 dans
# api/mew-chat-config.php. Puis : commit + push pour l'activer en ligne.
set -euo pipefail
cd "$(dirname "$0")/.."
code=$(python3 -c "import secrets as s; a='abcdefghijkmnpqrstuvwxyz23456789'; c=''.join(s.choice(a) for _ in range(28)); print('-'.join(c[i:i+7] for i in range(0, 28, 7)))")  # 140 bits
hash=$(printf %s "$code" | shasum -a 256 | cut -d' ' -f1)
perl -pi -e "s/^const MEW_CODE_SHA256 = '[0-9a-f]*';/const MEW_CODE_SHA256 = '$hash';/" api/mew-chat-config.php
grep -q "MEW_CODE_SHA256 = '$hash'" api/mew-chat-config.php || { echo "échec d'écriture de l'empreinte" >&2; exit 1; }
printf '\nCode d'"'"'accès du chat (affiché une seule fois) :\n\n    %s\n\nEmpreinte écrite dans api/mew-chat-config.php. Ensuite : commit + push.\n' "$code"
