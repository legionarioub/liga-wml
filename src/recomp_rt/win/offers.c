/* No offers from computer clubs for the players of human clubs (setting no_ai_offers, on by default).
 *
 * Every transfer offer goes into the game through TRANSFER_MANAGER::add_transfer_offer 0x8be300 (thiscall
 * (offer, arg), ret 8): it copies the offer into the offer array, schedules it, unsettles the player and posts
 * the news. The offer record holds the buying club's id at +8 and the player's staff id at +0xc
 * (TRANSFER_OFFER::init_transfer_offer 0x8e79b5..0x8e79ba). A loan offer is made by make_loan_offer 0x8bed60
 * (thiscall (player, club, ...), 6 arguments, ret 0x18), whose callers (0x842aec, 0x8fbc79) do not read its
 * result.
 *
 * The player's club: the contract manager [0xae1050] gives the player's contract (0x4cf5a0, thiscall
 * (staff)), its +4 is the club id (0x8e7923..0x8e7944). A club is a human manager's when
 * human_manager_is_human_club 0x600a50 (club, 0, 1, 0, 0) says so, as add_transfer_offer asks at 0x8be979.
 *
 * When the player's club is human and the buyer is not, the offer is not added: no news, no talks, no
 * unsettled player. The caller then frees its own copy as after any add. Offers between two human clubs and
 * offers of a human club for a computer club's player stay as they were. */
#include "win.h"
#include "options.h"

#include <stdio.h>
#include <stdlib.h>

#define CLUBS 0xae23b4u
#define CLUB_SIZE 0x245u
#define STAFF 0xae23bcu
#define STAFF_SIZE 0x6eu
#define CLUB_COUNT 0xae235cu
#define CONTRACTS 0xae1050u
#define CONTRACT_OF 0x4cf5a0u
#define HUMAN_CLUB 0x600a50u

static int is_human(uint32_t club)
{
    if (!club) return 0;
    Cpu saved = cpu;
    uint32_t a[5] = {club, 0, 1, 0, 0};
    int r = (int)rt_callback(HUMAN_CLUB, 5, a) & 0xff;
    cpu = saved;
    return r != 0;
}

static uint32_t club_of_staff(uint32_t staff)
{
    if (!staff) return 0;
    Cpu saved = cpu;
    cpu.ecx = rd32(g_mem, CONTRACTS);
    uint32_t a[1] = {staff};
    uint32_t contract = cpu.ecx ? rt_callback(CONTRACT_OF, 1, a) : 0;
    cpu = saved;
    if (!contract) return 0;
    int32_t id = (int32_t)rd32(g_mem, contract + 4);
    if (id < 0 || id >= (int32_t)rd32(g_mem, CLUB_COUNT)) return 0;
    return rd32(g_mem, CLUBS) + (uint32_t)id * CLUB_SIZE;
}

/* The league mediator (liga_host.c) blocks every offer that touches the two clubs of its match. */
int (*offers_liga_block)(uint32_t buyer, uint32_t seller);

static int blocked(uint32_t buyer, uint32_t staff)
{
    if (!buyer || !staff) return 0;
    uint32_t seller = club_of_staff(staff);
    if (offers_liga_block && offers_liga_block(buyer, seller)) return 1;
    if (!options_bool(OPT_NO_AI_OFFERS)) return 0;
    if (!seller || seller == buyer || !is_human(seller) || is_human(buyer)) return 0;
    if (getenv("RECOMP_OFFERS_LOG"))
        fprintf(stderr, "recomp: offers: no offer of club %08x for staff %08x of a human club\n", buyer, staff);
    return 1;
}

void o_008be300(void);
void o_008bed60(void);

RT_WRAP(008be300, add_transfer_offer)
{
    uint32_t offer = rt_arg(0);
    if (offer) {
        int32_t buyer_id = (int32_t)rd32(g_mem, offer + 8), staff_id = (int32_t)rd32(g_mem, offer + 0xc);
        uint32_t buyer = buyer_id >= 0 && buyer_id < (int32_t)rd32(g_mem, CLUB_COUNT)
                             ? rd32(g_mem, CLUBS) + (uint32_t)buyer_id * CLUB_SIZE : 0;
        uint32_t staff = staff_id >= 0 && rd32(g_mem, STAFF) ? rd32(g_mem, STAFF) + (uint32_t)staff_id * STAFF_SIZE : 0;
        if (blocked(buyer, staff)) { rt_ret_stdcall(0, 2); return; }
    }
    o_008be300();
}

RT_WRAP(008bed60, make_loan_offer)
{
    if (blocked(rt_arg(1), rt_arg(0))) { rt_ret_stdcall(0, 6); return; }
    o_008bed60();
}
