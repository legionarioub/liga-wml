# Research: limit a joiner's club choice to the two clubs of the match (league host, GS Mod v8)

Date: 2026-11-09. Branch `web-gs`. No code change. Image: `cm0102 - DB 2002-03.exe` (GS Mod v8, same file as
`/home/claude/gsmod/cm0102_2002.exe`), read with capstone (VA = file offset + 0x400000). Every function named below
was read in that image. The ranges read (0x822260..0x822eb4, 0x820950..0x820d32, 0x8230b0..0x823412,
0x823660..0x823886, 0x544820..0x5448b2) are byte for byte the same as the 3.9.68 `cm0102.exe` in `/home/claude/gsmod`.
Builds on `2026-11-09-liga-network-host.md` (sections 1 and 4), `2026-10-27-network-code-reading.md` (sections 7
and 13) and `2026-10-14-game-creation-inventory.md` (sections 1b to 1f).

Goal: the league mediator hosts the network game (restored league save, host holds the neutral club ABC). Each
joiner adds a human manager and must be able to take only club A or club B, the two clubs of the scheduled match
(club record pointers; club table [0xae23b4], 0x245 bytes a club, count [0xae235c]).

All of this runs on the HOST. A joiner's clicks reach the host's screen loop, which makes the joiner's channel
current (s16 [0xb77c7a]) and calls the input function of the screen on top of that channel; the host builds the
screens and sends them. So a runtime wrapper in the host's build sees every joiner's choice.

## 1. The Add Manager flow for a joiner

1. Join. `setup_on_network_player_joined` 0x838a80 (cdecl, short channel), the join callback:
   - If the manager list [0xb63c98] has a computer-controlled manager (+8 > 0) or one on holiday (+0xc > 0), it
     opens Manager Status (build 0x81ff10, input 0x820950) and clears slots 0..4 (0x838a85..0x838a95,
     0x838b86..0x838bf4). This is the league case when the host's ABC is on holiday or the save has humans with
     passwords.
   - Else, when the game runs ([0xdd7118] != 0), it opens the squad screen `open_club_squad_screen` 0x453d60(0, 0,
     0, 0, 0) and goes straight to `setup_add_human_manager` 0x820d40 (0x838b6f..0x838b81).
   - Else (setup not finished) it opens Manager Status on a remote channel with one record and then 0x820d40
     (0x838aa8..0x838b65).
2. "Adicionar Treinador" (Add Manager) is widget id 0x3fb. The left bar adds it when a free human manager row
   exists (`0x838c60`: a row of the 16 with +0x5f == 0, 0x838cda..0x838d02), no manager is being made on this channel
   (`0x838de0`: the channel's staff row has +0x5f == 5, 0x838de0..0x838e05), and no manager is computer controlled
   (list +8 == 0): 0x75de2e..0x75de56 (running game, also needs [0xdd711c]) and 0x7603ea..0x760420 (Manager
   Status). So while any human manager of the save is computer controlled (a password manager waiting for its
   owner, `setup_assign_restored_network_managers` 0x8387e0 at 0x83888d..0x8388a5), there is NO Add Manager button.
3. The click is handled in `menubar_handle_command` 0x7615d0 at 0x76400d..0x764058: a channel with no staff row
   calls 0x820d40 and returns -4; a channel that already has a manager gets a second record through
   `ScreenManager::add_manager_record` 0x7ff8f0(0x838a80, 0x838c00, 0) and returns -11. So one player can add a
   second manager and take a second club.
4. `setup_add_human_manager` 0x820d40: takes the first free row (+0x5f == 0) of the 16 human rows, stores it as the
   channel's staff (record +2, 0xb74c26 + 0x300*ch, 0x820e0f), clears the names, club +0x39 = 0, national team
   +0x24 = 0, state +0x5f = 5 ("being made", 0x820ec1), and pushes Enter Name (0x820f50 / 0x821520).
5. Enter Name -> Next -> Select Nationality (0x821900 / 0x822040) -> Next pushes Select Team with slot 0 =
   [0xae2d08] (first selected nation) (game-creation inventory 1b, 1c; push at 0x8221e8).

## 2. The Select Team screen and how a club is taken

### Build 0x822260 (cdecl, no arguments)

- If more than one nation is selected ([0xae2d04] > 1) it adds a "Nation" row (id 0x1f, data a nation) and lists
  only clubs whose nation (club +0x53) equals slot 0 (0x82268e..0x8226a1).
- For each club of the table (0x822667..0x8226f2) it keeps the club when `club_can_be_managed` 0x544820(club)
  (cdecl, returns AL, 0x8226a3..0x8226ae) is true and `database_is_national_team` 0x53b900(club) is 0
  (0x8226b0..0x8226bb). There is NO "already has a human manager" filter: human clubs are listed too, only drawn
  in another colour (0x600a50 at 0x82275d chooses the colour, 0x822772..0x822784).
- It sorts the list with `database_compare_clubs_by_short_name` 0x540080 (qsort 0x945333 at 0x822705) and adds each
  club as a button with id 0x7d5 (the generic club link) and data = club (`add_area_button` 0x8040a0 at 0x822795),
  plus nation / division cells.
- 0x544820 is called only once here, but it has 20 callers in the game (job vacancies, AI manager moves, ...).

### Input 0x8228f0 (cdecl, short widget)

Only id 0x1f (nation: slot 0 = data, slot 1 = 0, -11) and -3 (return 0); everything else goes to the side bar
(game-creation inventory 1d). A club row (id 0x7d5) is handled by the link part of the side bar: 0x764930 tests id
0x7d5 and opens `open_club_squad_screen` 0x453d60(club, 0, 0, 0, 0), return -4 (0x764930..0x7649a8).

### The club screen's "Take Control" button

- `add_club_screen_action_button` 0x482a40 (called once, from 0x45640b, the club screen build): when the current
  channel is making a manager (0x838de0 true) and the club has no human manager (`human_manager_is_human_club`
  0x600a50(club, 1, 1, 0, 0) == 0), it adds "Take Control" with id 0x64 (0x482a43..0x482a90). The test of
  `club_can_be_managed` 0x544820 at 0x482a69..0x482a72 is followed by six NOPs (0x482a74..0x482a79), so ANY club
  without a human manager gets the button, also clubs that Select Team does not list, and also clubs reached
  from the club screen through other links (league table, fixtures, ...). The list filter alone therefore does
  not stop a joiner.
- `handle_club_screen_action` 0x482d10 (called from 0x468932 and 0x46e205): id 0x64 (or command word 0x64)
  calls `open_take_control_confirm` 0x822a60(club = screen slot 0, 0) and returns -4 (0x482fb3..0x482fd3).
- `open_take_control_confirm` 0x822a60, cdecl(Club *club), returns nothing useful (the caller drops EAX): pushes
  the Please Confirm box (build 0x822aa0, input 0x822c50) and stores the club in slot 0 (0x822a60..0x822a91).
  It has exactly ONE caller, 0x482fc6, and the box's input 0x822c50 is referenced only from 0x822a67.
- `take_control_confirm_handle_input` 0x822c50, cdecl(short widget), returns an int screen result:
  - id 0x20 No: -2.
  - id 0x21 Yes: staff = channel staff (0x822d32), club = slot 0 (0x822d38). If 0x600a50(club, 1, 1, 0, 0): the
    game's own refusal box via `confirm_push` 0x591840(title [0xdd70a8] = "CM 01/02 GS Mod", "Already Controlled",
    "<manager> has already taken control of <club>.", 0, colour [0xae3184], colour [0xae31a8], 0x3b), return -4
    (0x822d48..0x822dec). If a match day runs and the club plays (`MATCH_DAY::is_club_playing` 0x6b59a0):
    "Playing In Match" box (code 0), return -4 (0x822ded..0x822e53). Else staff +0x5f = 1,
    `appoint_human_manager_to_club` 0x826f20(staff, club), attribute masking 0x5afd70, [0xdd6be4] = 0, return
    -10 (back to Manager Status) (0x822e58..0x822e93).
  - other ids: side bar 0x7615d0, then 0x7643d0.
  - 0x826f20 has only two callers: 0x822e5e (here) and 0x827d34 (`create_game_from_setup_file` 0x827110, the auto
    setup file; not a network path).

## 3. The other path: taking an existing human manager row on Manager Status

- Manager Status build 0x81ff10 makes a row clickable (id 0x18, data = staff) only for a human manager that is on
  holiday and held by no channel (`find_manager_channel` 0x7fffa0 == -1, 0x82033e..0x8203d1), or that is computer
  controlled ("Not Playing", `is_computer_controlled` 0x5fe040, 0x82042e..0x820497). A holiday manager held by a
  channel ("On Holiday (Watching)", e.g. the host's ABC on holiday) gets only a club link 0x7d5 (0x8203d6..0x820429),
  and the club screen offers no Take Control to a channel that is not making a manager (0x838de0).
- `setup_handle_manager_status_input` 0x820950, cdecl(short widget): id 0x18 reads the staff from the widget data
  (0x820bc9) and opens the password box (0x822ec0 / 0x8230b0) when `get_password` 0x5fde40 is not empty, else the
  resume confirm (0x823420 / 0x823660), slot 0 = staff (0x820bd4..0x820c6a).
- Password box Ok (id 0x24, 0x8230b0 at 0x8231d4) and resume confirm Yes (id 0x26, 0x823660 at 0x823736): if any
  channel holds the staff (0x7fffa0 != -1), "has already resumed control." box and -4 (0x8231de..0x823278,
  0x823740..0x8237d9). The password box accepts the manager's password or the master password
  "sportsinteractive" (0x82327f..0x823308). Then `set_computer_controlled` 0x5fe140(0, staff), `set_on_holiday`
  0x5fd2f0(0, staff), and the staff goes to the current channel (record +2, or a new record through 0x7ff8f0 when
  the channel already has a manager) (0x823363..0x8233f0, 0x8237da..0x823865).
- Consequences for the league:
  - The host's ABC is held by channel 0 even while on holiday, so no joiner can resume it (0x7fffa0).
  - A manager of A or B whose joiner left is on holiday and held by nobody (the leave path 0x838c00). Any other
    joiner can take it: with no password at once, with a password through the master password. The joiner who
    holds B could then hold A too.
  - Older human managers of the save (other clubs) are taken the same way.

## 4. Recommended hooks

### Main hook: `open_take_control_confirm` 0x822a60

`RT_WRAP(00822a60, liga_take_control)`, cdecl, one argument `Club *club = rt_arg(0)` (the caller pushes a second
dword 0 and cleans both, 0x482fb9..0x482fcb), result not read. It is the only way to the take confirm and so to
`appoint_human_manager_to_club` in a network game: Select Team row -> club screen -> Take Control -> 0x822a60.

```c
void o_00822a60(void);
RT_WRAP(00822a60, liga_take_control)
{
    uint32_t club = rt_arg(0);
    if (!liga_restrict_on() || liga_club_allowed(club)) { o_00822a60(); return; }
    /* refuse with the game's own box, as 0x822c50 does for "Playing In Match" (code 0) */
    uint32_t args[7] = {call(0x839570 /* title */, 0, NULL), heading, text, 0,
                        rd16(g_mem, 0xae3184), rd16(g_mem, 0xae31a8), 0};
    call(0x591840, 7, args);
    rt_ret_cdecl(0);            /* the caller (0x482fce) returns -4: the club screen stays, the box shows */
}
```

Decision `liga_club_allowed(club)`:
1. club == A or club == B (pointers into [0xae23b4]).
2. And no record of the current channel already holds a manager of A or B: ch = s16 [0xb77c7a]; for r <
   s16 [0xb77c5a + 2*ch], staff = [0xb74c26 + 0x300*ch + 0x30*r]; refuse when staff != 0, staff +0x5f == 1 and
   staff +0x39 is A or B. (A record's staff in state 5, the one being made, has club 0.) This stops one player
   from taking both clubs through a second "Add Manager".
3. A club already run by a human is left to the original: 0x822c50 shows "Already Controlled".

Text: heading e.g. "Clube Indisponível", text "Nesta partida só pode escolher <A> ou <B>." (club long name +4),
in guest memory from `win_static_alloc` + `win_put_str`, as `options_screen.c` does for its Kick confirm.

Equivalent alternative at the very end: wrap `take_control_confirm_handle_input` 0x822c50 (cdecl short widget,
returns int). Decode the id as the original does (widget index w != -1: id = word [[0xb74c4c + 0x300*ch] + 0xba966
+ 0x18c*w], 0 -> command word [0xdd6bde]; 0x822c84..0x822d18), and on id 0x21 read the club with
`get_screen_param` 0x7ff010 (thiscall S = 0xb74450, index 0, ret 4); refuse with the same `confirm_push` and
`rt_ret_cdecl(-4)` (exactly the original's "Playing In Match" path). More code, same effect; 0x822a60 gives the club
as an argument and refuses before the joiner sees a "Take control of X?" question.

### Optional, cosmetic: show only A and B in the Select Team list

Wrap the build 0x822260 (cdecl, no args) to set a static `in_select_team` around `o_00822260()`, and wrap
`club_can_be_managed` 0x544820 (cdecl(club), returns AL; `rt_ret_cdecl(0)` for "no") to return 0 for every club
other than A and B while `in_select_team` and the liga flag are set; outside the build call `o_00544820()`
unchanged (it has 19 other callers). Caveat: with several nations selected ([0xae2d04] > 1) the list shows only
the nation in slot 0, first [0xae2d08]; if A and B are of another nation the list is empty until the joiner picks
the nation (id 0x1f). The build wrapper can set slot 0 to A's nation (club +0x53) with `set_screen_param` 0x7ff270
(thiscall S, (0, nation, 0), ret 0xc) before calling the original when slot 0 holds neither club's nation.
This does not replace the main hook (the club screen's Take Control is shown for any club, section 2).

### Second hook: Manager Status rows (resume / password)

Wrap `setup_handle_manager_status_input` 0x820950 (cdecl short widget, returns int). Decode the id as above
(0x820b53..0x820b9d); on id 0x18 the staff is the widget data, dword [[0xb74c4c + 0x300*ch] + 0xba9a6 + 0x18c*w]
(0x820ba7..0x820bc9). Refuse (box, `rt_ret_cdecl(-4)`, no call of the original) when the staff's club (+0x39) is
neither A nor B, or when rule 2 above fails (the channel already holds A or B). The joiner who left A and comes
back can still take A's manager with its password. Who is who (the joiner of A taking B's manager after B's owner
left) is not a club question: either give every league manager a password and accept the master password hole, or
let the mediator compare the joiner with its expected manager (name) here.

## 5. Scope: does it touch the host or single player?

- The host never calls 0x822a60 in this flow: it takes ABC through the resume confirm (0x823660) on Manager
  Status. Single player and a network game you set up yourself also use 0x822a60 (new manager -> Select Team ->
  club screen -> Take Control), so the wrapper must act only while a runtime flag is set.
- Scope the flag as: the liga module set it (A and B known), this game hosts a network session ([0xb77c90] != 0 and
  host flag [0xb77c80] == 1), and the current channel is remote (record 0 player slot s16 [0xb74c24 + 0x300*ch]
  != 0, `scrman_add_player_record` 0x7ff630). Then the host's own channel, single player and a normal network game
  of the same program are untouched.
- The optional 0x544820 wrap acts only inside the Select Team build and with the flag, so job vacancies and the
  AI manager moves that call 0x544820 keep the original's answer.

## 6. Paths not covered (later in the game)

- A joiner who has a club can still apply for or accept another club's job during the game (the club screen's
  "Apply for Job" action of 0x482a40/0x482d10, and job offers). These do not go through 0x822a60 or 0x826f20. Not
  read here; for a single match window the mediator can watch the clubs of the two records (liga host note,
  section 1) and kick a joiner who leaves A or B.
- Add Manager is hidden while any human manager is computer controlled (section 1, step 2). If the league save
  keeps the league's human managers with passwords, joiners resume them on Manager Status (section 3) instead of
  adding new ones, and the second hook is the one that matters.

## Open points

- Not run: the wrapper and the refusal box on a joiner's channel (the box is a screen of the current channel, as
  the original's "Already Controlled" box, so it should show on the joiner's screen).
- [0xdd711c] in the left bar's Add Manager test (0x75de22) was not identified.
