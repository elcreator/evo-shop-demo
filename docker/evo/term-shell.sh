#!/usr/bin/env bash
# The shell ttyd opens for each browser tab (/term/): bash in core/ as www-data.
cd /var/www/html/core
export HOME=/tmp/term-home TERM=xterm-256color
mkdir -p "$HOME"
cat > "$HOME/.bashrc" <<'RC'
PS1='\[\e[1;32m\]shop\[\e[0m\]:\[\e[1;34m\]core\[\e[0m\]$ '
alias ll='ls -la'
echo "evo-shop-demo terminal: php artisan list | grep -E 'afina|avoucher|emcp|ast:'"
RC
exec bash --rcfile "$HOME/.bashrc" -i
