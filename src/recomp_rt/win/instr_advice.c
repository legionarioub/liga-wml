/* What a player instruction does in the match engine, for one player (tactic_assistant.c: the tooltip of an
 * option in the player instructions dialog, and the warnings in a dot's tooltip).
 * docs/research/2026-11-07-player-instructions.md. Texts in Portuguese, cp1252. */
#include "win.h"

#include <stdio.h>
#include <string.h>

enum { ACCELERATION = 1, AGGRESSION, AGILITY, ANTICIPATION, BALANCE, BRAVERY, CREATIVITY, CROSSING,
       DECISIONS, DETERMINATION, DRIBBLING, FINISHING, FLAIR, HANDLING, HEADING, INFLUENCE, JUMPING,
       LONG_SHOTS, MARKING, OFF_THE_BALL, PACE, PASSING, POSITIONING, REFLEXES, SET_PIECES, STAMINA,
       STRENGTH, TACKLING, TEAMWORK, TECHNIQUE, WORK_RATE };

static int attr(uint32_t staff, int k)
{
    if (!staff) return 10;
    Cpu saved = cpu;
    uint32_t a[2] = {staff, (uint32_t)k};
    int v = (int)(rt_callback(0x5431e0u, 2, a) & 0xff);       /* the profile's getter, cdecl (staff, k) */
    cpu = saved;
    return v > 20 ? 20 : v;
}

/* The chance in % that the player follows run with ball, hold up and long shots (0x7126ee): a forward
 * 1 - 1/Teamwork, the others 1 - 1/(4 Teamwork). */
static int obey(uint32_t staff, uint16_t pos)
{
    int tw = attr(staff, TEAMWORK);
    if (tw < 1) tw = 1;
    double p = (pos & 0x40) ? 1.0 - 1.0 / tw : 1.0 - 1.0 / (4.0 * tw);
    return (int)(p * 100.0 + 0.5);
}

#define OUT(...) snprintf(out + strlen(out), size - strlen(out), __VA_ARGS__)

/* The advice for choosing option value (lo word, or the high word when hi) for this player in a slot with code
 * pos. Returns 0 good, 1 neutral, 2 bad. */
int instr_advice(uint32_t staff, uint16_t pos, int hi, uint32_t v, char *out, size_t size)
{
    out[0] = 0;
    int central = !(pos & 0x880), gk = pos & 1;
    if (hi) {
        if (v == 1) {
            int vis = attr(staff, CREATIVITY);
            OUT("Bolas em profundidade: o passe para o espa\xe7o depende da Criatividade do passador (%d)\n"
                "e de Velocidade x Antecipa\xe7\xe3o de quem recebe.\n", vis);
            OUT(vis >= 15 ? "Bom para ele.\n" : "Criatividade baixa: rende pouco.\n");
            return vis >= 15 ? 0 : 2;
        }
        if (v == 4) {
            int cro = attr(staff, CROSSING), tw = attr(staff, TEAMWORK);
            OUT("Cruzar: corrida pela ponta at\xe9 a linha de fundo e cruzamento (+3 de Cruzamento num humano).\n"
                "Cruzamento %d, Trabalho em Equipe %d.\n", cro, tw);
            if (central) { OUT("Ele n\xe3o joga aberto: quase n\xe3o usa.\n"); return 2; }
            OUT(cro >= 14 ? "Bom para ele.\n" : "Cruzamento baixo: perde a bola.\n");
            return cro >= 14 ? 0 : 2;
        }
        OUT("\"N\xe3o\": o motor n\xe3o l\xea esta op\xe7\xe3o (igual a deixar sem marcar).\n");
        return 1;
    }
    switch (v) {
    case 0x1: OUT("Passe do time: segue a instru\xe7\xe3o de equipe.\n"); return 1;
    case 0x2: OUT("Misto: o motor n\xe3o l\xea esta op\xe7\xe3o (igual a Time).\n"); return 1;
    case 0x4: OUT("Curto: +250 para passes de at\xe9 2 casas, fora do ter\xe7o final.\n"
                  "O passe curto \xe9 o mais certeiro (depende do Passe).\n"); return 0;
    case 0x8: OUT("Direto: s\xf3 tira prefer\xeancia do passe curto (-750).\n"
                  "Vale s\xf3 com T\xe9""cnica muito alta (%d).\n", attr(staff, TECHNIQUE));
        return attr(staff, TECHNIQUE) >= 18 ? 1 : 2;
    case 0x10: OUT("Longo: N\xc3O ADIANTA. O passe longo nunca acontece no motor (bug do jogo):\n"
                   "s\xf3 tira prefer\xeancia do passe curto (-1000).\n"); return 2;
    case 0x20: case 0x40: case 0x80: case 0x100:
        OUT("Dire\xe7\xe3o do passe: +1000 para quem est\xe1 naquele lado. N\xe3o depende de atributo.\n"); return 1;
    case 0x200: OUT("Desarme do time.\n"); return 1;
    case 0x400: OUT("Normal: o motor n\xe3o l\xea esta op\xe7\xe3o (igual a Time).\n"); return 1;
    case 0x800: {
        int t = attr(staff, TACKLING);
        OUT("Leve: entra em metade das divididas (peso 0,5). Desarme %d.\n", t);
        OUT(t <= 7 ? "Bom para quem desarma mal.\n" : "Ele desarma bem: perde bolas que ganharia.\n");
        return t <= 7 ? 0 : 2;
    }
    case 0x1000: OUT("Duro: peso 4 contra 2 do normal; quase n\xe3o ganha mais bolas.\n"
                     "Fora de casa o juiz \xe9 mais rigoroso com o visitante.\n"); return 2;
    case 0x2000: OUT("Press\xe3o do time.\n"); return 1;
    case 0x4000: OUT("N\xe3o: o motor n\xe3o l\xea esta op\xe7\xe3o (igual a Time).\n"); return 1;
    case 0x8000: {
        int s = attr(staff, STAMINA), age = (int16_t)rd16(g_mem, staff + 0x18u);
        int need = age >= 34 ? 19 : age < 20 ? 18 : 17;
        OUT("Press\xe3o: fecha em at\xe9 1,5-2 casas; cada movimento gasta +%d%% de f\xf4lego.\n", 55 - 5 * s / 2);
        OUT("Resist\xeancia %d (bom a partir de %d na idade dele).\n", s, need);
        return s >= need && age < 36 ? 0 : 2;
    }
    case 0x100000: OUT("N\xe3o: o motor n\xe3o l\xea esta op\xe7\xe3o.\n"); return 1;
    case 0x200000: {
        uint32_t pd = staff ? rd32(g_mem, staff + 0x61) : 0;
        int fr = pd ? rd8(g_mem, pd + 0x1a) : 0, f = pd ? rd8(g_mem, pd + 0x15) : 0;
        if ((pos & 0x20) && central) {
            OUT("Papel livre: no MA central o motor usa a nota Livre (%d) no lugar de Atacante (%d).\n", fr, f);
            return fr > f ? 0 : 2;
        }
        OUT("Fora do MA central s\xf3 faz ele sair da posi\xe7\xe3o com a bola fora do ter\xe7o final\n"
            "(chance pela nota Livre %d).\n", fr);
        return 2;
    }
    case 0x400000: OUT("N\xe3o: o motor n\xe3o l\xea esta op\xe7\xe3o.\n"); return 1;
    case 0x800000:
        if (pos & 0x60) { OUT("Correr para a frente: atacante e meia-atacante correm em quase toda jogada.\n"); return 0; }
        if ((pos & 0xe) && central) {
            OUT("Correr para a frente: zagueiro/volante central sairia correndo em metade das jogadas\n"
                "e deixa buraco atr\xe1s.\n");
            return 2;
        }
        OUT("Correr para a frente: jogador aberto ou meia corre quando Sem Bola vence um sorteio.\n"
            "Ele vira alvo de marca\xe7\xe3o do advers\xe1rio.\n");
        return 1;
    case 0x1000000: case 0x4000000: case 0x10000000:
        OUT("N\xe3o: o motor n\xe3o l\xea esta op\xe7\xe3o.\n"); return 1;
    case 0x2000000: {
        int tec = attr(staff, TECHNIQUE), pace = attr(staff, PACE), acc = attr(staff, ACCELERATION);
        OUT("Conduzir: a corrida \xe9 decidida por T\xe9""cnica (%d), Velocidade (%d) e Acelera\xe7\xe3o (%d).\n", tec, pace, acc);
        OUT("Ele segue a instru\xe7\xe3o em %d%% das vezes (Trabalho em Equipe).\n", obey(staff, pos));
        return tec >= 15 && pace + acc >= 28 ? 0 : 2;
    }
    case 0x8000000: {
        int v2 = attr(staff, TECHNIQUE) + (attr(staff, STRENGTH) + attr(staff, BALANCE)) / 2;
        OUT("Segurar a bola: no campo advers\xe1rio, de costas para o gol.\n"
            "T\xe9""cnica + (For\xe7""a + Balan\xe7o)/2 = %d (bom a partir de 30).\n", v2);
        OUT("Ele segue a instru\xe7\xe3o em %d%% das vezes (Trabalho em Equipe).\n", obey(staff, pos));
        return (pos & 0x40) && v2 >= 30 ? 0 : 2;
    }
    case 0x20000000: {
        int ls = attr(staff, LONG_SHOTS), fl = attr(staff, FLAIR), tec = attr(staff, TECHNIQUE);
        OUT("Chutes de longe: de 2 a 4,5 casas do gol. Remate Longe %d, Imprevisibilidade %d, T\xe9""cnica %d.\n",
            ls, fl, tec);
        OUT("Cada ponto de Remate Longe ajuda pouco: s\xf3 para chutadores de verdade.\n");
        OUT("Ele segue a instru\xe7\xe3o em %d%% das vezes (Trabalho em Equipe).\n", obey(staff, pos));
        return ls >= 15 && tec >= 14 && ls + fl >= 30 ? 0 : 2;
    }
    case 0x10000: case 0x40000: OUT("Normal: o motor n\xe3o l\xea esta op\xe7\xe3o.\n"); return 1;
    case 0x20000:
        if (gk) { OUT("BUG DO JOGO: o goleiro sobe de verdade para a \xe1rea. N\xe3o marque.\n"); return 2; }
        OUT("Bola parada no ataque: vai para a pequena \xe1rea (+100 x Impuls\xe3o). Impuls\xe3o %d, Cabeceio %d.\n",
            attr(staff, JUMPING), attr(staff, HEADING));
        return attr(staff, JUMPING) >= 14 ? 0 : 1;
    case 0x40000000: OUT("Bola parada no ataque: fica no meio-campo.\n"); return 1;
    case 0x80000:
        OUT("Bola parada na defesa: fica na pr\xf3pria \xe1rea. Impuls\xe3o %d, Cabeceio %d, For\xe7""a %d.\n",
            attr(staff, JUMPING), attr(staff, HEADING), attr(staff, STRENGTH));
        return attr(staff, JUMPING) >= 14 ? 0 : 1;
    case 0x80000000u: OUT("Bola parada na defesa: fica no meio-campo como sa\xed""da.\n"); return 1;
    default: return 1;
    }
}

/* The warnings for the instructions a slot has now (only the bad ones), appended to out. */
void instr_warnings(uint32_t staff, uint16_t pos, uint32_t lo, uint32_t hi, char *out, size_t size)
{
    static const uint32_t groups[] = {0x1f, 0x1e00, 0xe000, 0x300000, 0xc00000, 0x3000000, 0xc000000, 0x30000000,
                                      0x30000 | 0x40000000u, 0xc0000 | 0x80000000u};
    char one[600];
    for (unsigned g = 0; g < sizeof groups / sizeof *groups; g++) {
        uint32_t v = lo & groups[g];
        if (!v || (v & (v - 1))) continue;
        if (instr_advice(staff, pos, 0, v, one, sizeof one) == 2) {
            char *nl = strchr(one, '\n');
            if (nl) nl[1] = 0;
            snprintf(out + strlen(out), size - strlen(out), "Instru\xe7\xe3o: %s", one);
        }
    }
    for (uint32_t g = 0x3; g <= 0xc; g <<= 2) {
        uint32_t v = hi & g;
        if (!v || (v & (v - 1))) continue;
        if (instr_advice(staff, pos, 1, v, one, sizeof one) == 2) {
            char *nl = strchr(one, '\n');
            if (nl) nl[1] = 0;
            snprintf(out + strlen(out), size - strlen(out), "Instru\xe7\xe3o: %s", one);
        }
    }
}

/* Every instruction the engine reads, as advice for this player in a slot with code pos: what to set ("Coloque")
 * and what not to set ("Evite"), each with the first line of its reason. For a joiner, who cannot read the
 * slot's instructions from the host's Overview (net_tactics.c). */
void instr_summary(uint32_t staff, uint16_t pos, char *out, size_t size)
{
    static const struct { uint32_t v; int hi; const char *name; } opts[] = {
        {0x4, 0, "Passe: Curto"}, {0x8, 0, "Passe: Direto"}, {0x10, 0, "Passe: Longo"},
        {0x800, 0, "Desarme: Leve"}, {0x1000, 0, "Desarme: Duro"},
        {0x8000, 0, "Press\xe3o: Sim"},
        {0x200000, 0, "A\xe7\xe3o Livre: Sim"},
        {0x800000, 0, "Movimentos Frente: Sim"},
        {0x2000000, 0, "Correr com Bola: Sim"},
        {0x8000000, 0, "Segurar Bola: Sim"},
        {0x20000000, 0, "Remates Longe: Sim"},
        {0x20000, 0, "Bolas Paradas (A): na \xe1rea"},
        {0x80000, 0, "Bolas Paradas (D): na \xe1rea"},
        {0x1, 1, "Passes Costas Defesa: Sim"}, {0x4, 1, "Cruzamentos: Sim"},
    };
    char one[700], good[1500] = "", bad[1500] = "";
    for (unsigned i = 0; i < sizeof opts / sizeof *opts; i++) {
        int r = instr_advice(staff, pos, opts[i].hi, opts[i].v, one, sizeof one);
        if (r == 1) continue;
        /* the reason: the first sentence, without the option's own name before ':' */
        char *why = one, *colon = strchr(one, ':');
        if (colon && colon - one < 24) why = colon + 1;
        while (*why == ' ') why++;
        char *end = why + strcspn(why, ".\n");
        if (end - why > 58) end = why + 58;
        *end = 0;
        char *dst = r == 0 ? good : bad;
        snprintf(dst + strlen(dst), sizeof good - strlen(dst), "  %s (%s)\n", opts[i].name, why);
    }
    if (good[0]) snprintf(out + strlen(out), size - strlen(out), "Coloque:\n%s", good);
    if (bad[0]) snprintf(out + strlen(out), size - strlen(out), "Evite:\n%s", bad);
}
