# NPC turns on an existing Docker world

Run `docker exec --user www-data travianz-web php scripts/migrate-bots.php` after updating an existing world, before serving the updated game. The command preserves configured targets and existing NPCs. Fresh installations already create the tables.

The service runs one world settlement followed by due NPC turns. For the Docker Compose deployment with container name `travianz-web`, install both unit files in `/etc/systemd/system/`, run `systemctl daemon-reload`, then `systemctl enable --now travianz-world.timer`. Use a single world scheduler. If you already schedule `cron.php --once`, run `php scripts/bot-turn.php` after it in that scheduler instead.

Open the NPC settings from the admin menu. The target population defaults to zero.
