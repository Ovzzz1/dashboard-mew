<?php
// Empreintes sha256 des deux secrets du chat Mew. Le repo est PUBLIC : jamais de secret
// en clair ici, seulement l'empreinte de secrets aléatoires ≥ 128 bits (inattaquable).
// Vide = rôle désactivé (le chat répond 503).
//
//  - MEW_CODE_SHA256   : code élève, généré par Matéo dans SON terminal :
//                        tools/mew-chat-code.sh (affiche le code, écrit l'empreinte ici)
//  - MEW_RELAIS_SHA256 : jeton du relais, généré SUR LE VPS (/etc/mew/relais_token,
//                        root 600) ; seule l'empreinte est recopiée ici.
// Rotation : nouveau secret → nouvelle empreinte → commit + push.
const MEW_CODE_SHA256 = 'f127fe5f548976ea5d7077a2387507b0f232a3e9e0a2f1baca1e06909a6266a9';
const MEW_RELAIS_SHA256 = '75cc4e0c75a9e9297f844c532098bbb09ad76cd82ff72b3eaf9e5ea99163ad9d';
