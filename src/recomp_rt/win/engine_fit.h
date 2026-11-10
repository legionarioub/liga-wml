/* The match engine's view of a player in a position: the out-of-position "fit" of
 * MATCH_PLAYER::calc_ratings 0x6eecb0 and the attributes that the engine's ratings use for each role.
 * docs/research/2026-11-07-tactic-engine-rules.md (section 2) and 2026-11-07-attributes-per-position.md. */
#ifndef ENGINE_FIT_H
#define ENGINE_FIT_H

#include <stddef.h>
#include <stdint.h>

/* Position code bits (0x9cc368): line GK 1, SW 2, D 4, DM 8, M 0x10, AM 0x20, F 0x40; side L 0x80,
 * CL 0x100, C 0x200, CR 0x400, R 0x800. */
enum { EF_ROLE_GK, EF_ROLE_DC, EF_ROLE_DLR, EF_ROLE_WB, EF_ROLE_DMC, EF_ROLE_MC, EF_ROLE_MLR, EF_ROLE_AMC,
       EF_ROLE_AMLR, EF_ROLE_FC, EF_ROLES };

/* The engine's fit (<= 0, 0 = no penalty) of the player data pd (staff +0x61) in a slot with primary code
 * pos and secondary code sec (0: none), with free role Yes or not. why, when not NULL, gets the reasons in
 * Portuguese, one per line. */
int engine_fit(uint32_t pd, uint16_t pos, uint16_t sec, int free_role, char *why, size_t size);

/* The role of a position code (for the attribute list). */
int engine_role(uint16_t pos, uint16_t sec);

/* The attributes (1..31, the game's numbering of 0x5428a0) that matter for a role, most weight first,
 * ended by 0. */
const uint8_t *engine_role_attributes(int role);

/* The code of the player's best position (the highest fit, the slot's both codes the same), and its fit. */
uint16_t engine_best_position(uint32_t pd, int *fit);

/* A short name of a position code in Portuguese (GO, DC, MD, ...). */
const char *engine_position_name(uint16_t code);

/* Player rows (the 70 bytes of player data, table 10 of a save) given by value: pass ENGINE_FIT_LOCAL + k as pd for
 * row k (net_focus.c, net_tactics.c). */
#define ENGINE_FIT_LOCAL 0xffffff00u
#define ENGINE_FIT_LOCAL_ROWS 16
extern uint8_t engine_fit_local[ENGINE_FIT_LOCAL_ROWS][70];

#endif
