/* The wraps of the kept files (files.c, "Kept files"): the scopes in which a closed handle of
 * "player stats history.tmp" keeps its host file open. I/O speed only: the bytes are the same (item 151).
 * Moved from files.c so that the pure build (RECOMP_PURE, docs/research/2026-11-08-pure-build-plan.md) leaves
 * them out: the generator reads wrap lines without the preprocessor, so a wrap that a build drops must be in a
 * file that build does not take. */
#include "win.h"

void win_keep_files_begin(void);
void win_keep_files_end(void);

void o_007c1350(void);

/* PlayerStats::end_season_for_key_nation 0x7c1350, thiscall (key nation), ret 4. */
RT_WRAP(007c1350, keep_files_archive)
{
    win_keep_files_begin();
    o_007c1350();
    win_keep_files_end();
}

void o_007bfd50(void);

void o_005aff00(void);

/* FOG_OF_WAR_MAP::FOG_OF_WAR_MAP 0x5aff00 (item 151): the last "Initialising game data" of a new game reads the
 * history of each player through PlayerStats::build_career_history 0x7c3e40 and FILE_LLIST::get_nodes 0x58f120,
 * which opens the file for read (access 0x80000000, OPEN_EXISTING) 14,706 times in a 2025/26 start with four
 * nations. */
RT_WRAP(005aff00, keep_files_fog)
{
    win_keep_files_begin();
    o_005aff00();
    win_keep_files_end();
}

/* PlayerStats::PlayerStats 0x7bfd50, thiscall, the "Player histories" step of a new game (item 151). */
RT_WRAP(007bfd50, keep_files_histories)
{
    win_keep_files_begin();
    o_007bfd50();
    win_keep_files_end();
}
