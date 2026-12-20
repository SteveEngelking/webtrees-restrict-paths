# Restrict Paths – webtrees module

A custom module for [webtrees](https://webtrees.net) 2.2.

If a member, editor or moderator has not signed in for a set number of months, the module
changes their **“Restrict to immediate family”** setting to a set number of relationship steps.
For example, with a path length of 2 they can still see their grandchildren, aunts and
step-children, but not their first cousins.

## Features

- No cron job needed: the check runs once a day during an ordinary page visit, and also when a
  user signs in (or sets a new password), before webtrees records the new sign-in time.
- Choose which family trees are checked. New trees are included automatically.
- Managers and administrators are never changed, and a stricter setting is never relaxed.
- If you relax a restriction by hand, the module leaves it alone until that user goes inactive again.
- Users who have never signed in are counted from the date their account was created.
- A table on the settings page shows each user, their last activity, their current setting and
  what the next check will do, with a filter by family tree.
- Every change is written to the webtrees site log.
- English and German.

## Installation

1. Download `restrict_paths-x.y.z.zip` from the
   [latest release](https://github.com/SteveEngelking/webtrees-restrict-paths/releases/latest)
   and unzip it.
2. Upload the `restrict_paths` folder into the `modules_v4` folder of webtrees.
   To update, replace the folder; your settings are kept.

   If you use **Code → Download ZIP** instead, rename the folder to `restrict_paths` before
   uploading. The folder name matters: webtrees stores the module’s settings under it.
3. In the control panel, go to **Modules** and open the settings for **Restrict paths**.
4. Set the months, the relationship steps and the family trees, and save with
   **“Restrict inactive users automatically”** switched off. The table shows what would happen.
5. When it looks right, tick **“Restrict inactive users automatically”** and save. The first
   check runs straight away.

Users who are not linked to an individual in a tree are shown in red: webtrees ignores the
path length for them, so they cannot be restricted. Link them to their own record in the user
administration.

## Requirements

webtrees 2.2 (tested with 2.2.6) and PHP 8.3 or later.

## Licence

GNU General Public License, version 3 or later. See [LICENSE.md](LICENSE.md).
