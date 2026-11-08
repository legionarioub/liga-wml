# The web build of the recompiled game (prototype, docs/research/2026-11-08-web-port-design.md).
#
#   make -f tools/web/Makefile EXE=/path/to/cm0102.exe -j2          # everything: gen, objects, link
#   make -f tools/web/Makefile EXE=... gen                         # only the generated C
#   make -f tools/web/Makefile EXE=... objs                        # only the objects (compile-time measurement)
#   make ... -o build-web/recomp/recomp.stamp link                 # relink without regenerating the C
#
# Needs emcc on PATH (EMSDK=/home/claude/emsdk adds $(EMSDK)/bin), Python with capstone, the SDL2 2.32 headers
# (SDL2_INCLUDE, only the headers: the web build has its own SDL subset, src/recomp_rt/web/web_sdl.c) and the Mbed TLS
# sources (MBEDTLS_SRC) until the web build drops secure.c. Output: build-web/ (git ignores build-*/).
#
# The pure build of a mod's exe (docs/research/2026-11-08-web-gs-mvp.md), here GS Mod:
#
#   make -f tools/web/Makefile PURE=1 EXE=/home/claude/gsmod/cm0102_2002.exe OUT=build-web-gs -j2
#
# PURE=1 mirrors CMake's -DRECOMP_PURE=ON -DRECOMP_ANY_EXE=1 -DRECOMP_EXTRA_ENTRIES=0x602762: the platform files only
# (the list below), no Mbed TLS, no link pass, no seasons; the network goes through web/net_web.c (the relay).
#
# Memory layout: RECOMP_WEB selects the compact guest map of rt_host.h (all guest regions below RT_GUEST_SPAN), so
# that the guest fits in wasm32 memory beside emscripten's own heap.

ROOT      := $(abspath $(dir $(lastword $(MAKEFILE_LIST)))/../..)
OUT       ?= $(ROOT)/build-web
EXE       ?= /home/claude/game/cm0102.exe
EMSDK     ?= /home/claude/emsdk
# Resolved before $(EMSDK)/bin goes first on PATH: its Python has no capstone.
ifndef PYTHON
PYTHON    := $(shell command -v python3)
endif
SDL2_INCLUDE ?= /home/claude/web-deps/sdl2/SDL2-2.32.10/include
MBEDTLS_SRC  ?= /home/claude/cm0102-bosman-edition/build/_deps/mbedtls-src
SHARDS    := 128
VERSION   := 0.7.0

export PATH := $(EMSDK)/bin:$(PATH)
CC        := emcc

PURE      ?=
IMAGE_NAME ?= cm0102 - DB 2002-03.exe
EXTRA_ENTRIES ?= 0x602762

GEN       := $(OUT)/recomp/gen
SHARD_IDS := $(shell seq -f '%03g' 0 $$(($(SHARDS) - 1)))
GEN_C     := $(GEN)/table.c $(foreach i,$(SHARD_IDS),$(GEN)/fn_$(i).c)
ifeq ($(PURE),1)
PURE_FILES := advapi32 com crt ddraw dsound files folder_names kernel32 keys locale main net net_core options seh \
              testrun user32 waits other_exe_guards
RT_WIN    := $(foreach f,$(PURE_FILES),$(ROOT)/src/recomp_rt/win/$(f).c) \
             $(ROOT)/src/recomp_rt/pure/settings.c $(ROOT)/src/recomp_rt/pure/stubs.c
RT_C      := $(ROOT)/src/recomp_rt/rt.c $(ROOT)/src/recomp_rt/heap.c $(RT_WIN) \
             $(ROOT)/src/recomp_rt/host/posix.c $(wildcard $(ROOT)/src/recomp_rt/web/*.c)
GEN_ENV   := env RECOMP_PURE=1 RECOMP_ANY_EXE=1 RECOMP_EXTRA_ENTRIES=$(EXTRA_ENTRIES)
PURE_DEFS := -DRECOMP_PURE=1 -DRECOMP_PURE_MOD_GUARDS=1 -DCM0102_USER_FOLDER='"cm0102-pure"' \
             -DCM0102_IMAGE_NAME='"$(IMAGE_NAME)"' -DCM0102_WINDOW_TITLE='"CM 01/02 ($(IMAGE_NAME), pure)"' \
             -DWEB_IMAGE_SIZE=$(shell stat -c %s $(EXE)) -I$(ROOT)/src/recomp_rt/pure
CM3_C     :=
TLS_C     :=
SEASONS_C :=
else
RT_WIN    := $(wildcard $(ROOT)/src/recomp_rt/win/*.c)
RT_C      := $(ROOT)/src/recomp_rt/rt.c $(ROOT)/src/recomp_rt/heap.c $(RT_WIN) \
             $(ROOT)/src/recomp_rt/host/posix.c $(ROOT)/src/recomp_rt/host/net_posix.c \
             $(ROOT)/src/recomp_rt/host/link.c $(ROOT)/src/recomp_rt/host/link_pass.c \
             $(filter-out %/net_web.c,$(wildcard $(ROOT)/src/recomp_rt/web/*.c))
GEN_ENV   :=
PURE_DEFS :=
CM3_C     := $(ROOT)/src/cm3/key_comp_names.c $(ROOT)/src/cm3/key_ids_table.c
TLS_C     := $(wildcard $(MBEDTLS_SRC)/library/*.c)
SEASONS_C := $(OUT)/seasons/comp_classes.c
endif
RT_CPP    := $(wildcard $(ROOT)/src/recomp_rt/web/*.cpp)
# web_http_fs.cpp is a WasmFS backend: it needs WasmFS's internal headers.
WASMFS_INC = $(shell $(EMSDK)/bin/em-config EMSCRIPTEN_ROOT)/system/lib/wasmfs

# -pthread on every object: the memory is a SharedArrayBuffer and the game runs in a worker (PROXY_TO_PTHREAD).
COMMON    := -pthread -fno-strict-aliasing -fwrapv -DRECOMP_WEB=1
GEN_FLAGS := -O1 -w $(COMMON) -I$(ROOT)/src/recomp_rt -I$(ROOT)/src/recomp_rt/win -I$(GEN)
RT_FLAGS  := -O1 -w $(COMMON) -I$(ROOT)/src/recomp_rt -I$(ROOT)/src/recomp_rt/win -I$(GEN) -I$(SDL2_INCLUDE) \
             -I$(MBEDTLS_SRC)/include -DMBEDTLS_USER_CONFIG_FILE='"$(ROOT)/src/recomp_rt/win/tls_config.h"' \
             -DCM0102_DEFAULT_EXE='"/game/cm0102.exe"' -DCM0102_VERSION='"$(VERSION)"' $(PURE_DEFS)
CM3_FLAGS := -O1 -w $(COMMON) -I$(ROOT)/include
TLS_FLAGS := -O1 -w -pthread -I$(MBEDTLS_SRC)/include -I$(MBEDTLS_SRC)/library \
             -DMBEDTLS_USER_CONFIG_FILE='"$(ROOT)/src/recomp_rt/win/tls_config.h"'

GEN_O     := $(patsubst $(GEN)/%.c,$(OUT)/obj/gen/%.o,$(GEN_C))
RT_O      := $(patsubst $(ROOT)/src/%.c,$(OUT)/obj/rt/%.o,$(RT_C) $(CM3_C)) \
             $(patsubst $(ROOT)/src/%.cpp,$(OUT)/obj/rt/%.o,$(RT_CPP))
TLS_O     := $(patsubst $(MBEDTLS_SRC)/library/%.c,$(OUT)/obj/tls/%.o,$(TLS_C))
SEASONS_O := $(if $(SEASONS_C),$(OUT)/obj/seasons/comp_classes.o)

# The link. INITIAL_MEMORY is emscripten's own heap at the start; the guest span (RT_GUEST_SPAN, rt_host.h) is one
# aligned block of it taken by host_reserve (src/recomp_rt/web/web_host.c). MAXIMUM_MEMORY 4 GB: wasm32's limit.
# STACK_SIZE / DEFAULT_PTHREAD_STACK_SIZE: the C stack in linear memory (only address-taken locals live there).
LDFLAGS   := -pthread -sPROXY_TO_PTHREAD=1 -sALLOW_MEMORY_GROWTH=1 -sINITIAL_MEMORY=64MB -sMAXIMUM_MEMORY=4GB \
             -sSTACK_SIZE=16MB -sDEFAULT_PTHREAD_STACK_SIZE=16MB -sWASMFS=1 \
             -sMODULARIZE=1 -sEXPORT_NAME=CM0102 -sENVIRONMENT=web,worker -sPTHREAD_POOL_SIZE=4 \
             -sWASM_BIGINT=1 -O1 -sDEFAULT_LIBRARY_FUNCS_TO_INCLUDE='$$stringToNewUTF8,$$UTF8ToString'

.PHONY: all gen objs gen-objs rt-objs link
all: link
gen: $(OUT)/recomp/recomp.stamp
objs: gen-objs rt-objs
gen-objs: $(GEN_O)
rt-objs: $(RT_O) $(TLS_O) $(SEASONS_O)
link: $(OUT)/site/cm0102.js

$(OUT)/recomp/recomp.stamp: $(wildcard $(ROOT)/tools/recomp/*.py) $(ROOT)/tools/recomp/functions.txt $(RT_WIN)
	@mkdir -p $(OUT)/recomp
	$(GEN_ENV) $(PYTHON) -I $(ROOT)/tools/recomp/recomp.py --exe $(EXE) --out $(OUT)/recomp \
	    --functions $(ROOT)/tools/recomp/functions.txt --all --entries 0x947a13 --shards $(SHARDS) \
	    $(foreach f,$(RT_WIN),--runtime $(f)) --stamp $@

$(GEN_C): $(OUT)/recomp/recomp.stamp

ifneq ($(SEASONS_C),)
$(SEASONS_C): $(ROOT)/tools/seasons/make_comp_classes.py
	@mkdir -p $(dir $@)
	$(PYTHON) -I $< --exe $(EXE) --out $@
endif

$(OUT)/obj/gen/%.o: $(GEN)/%.c
	@mkdir -p $(dir $@)
	$(CC) -c $(GEN_FLAGS) $< -o $@

$(OUT)/obj/rt/cm3/%.o: $(ROOT)/src/cm3/%.c
	@mkdir -p $(dir $@)
	$(CC) -c $(CM3_FLAGS) $< -o $@

# The game's main becomes recomp_main: web/web_host.c has main(), which builds the file tree first.
$(OUT)/obj/rt/recomp_rt/win/main.o: $(ROOT)/src/recomp_rt/win/main.c $(OUT)/recomp/recomp.stamp
	@mkdir -p $(dir $@)
	$(CC) -c $(RT_FLAGS) -Dmain=recomp_main $< -o $@

$(OUT)/obj/rt/%.o: $(ROOT)/src/%.c $(OUT)/recomp/recomp.stamp
	@mkdir -p $(dir $@)
	$(CC) -c $(RT_FLAGS) $< -o $@

$(OUT)/obj/rt/%.o: $(ROOT)/src/%.cpp
	@mkdir -p $(dir $@)
	em++ -c -O1 -std=c++17 -pthread -I$(WASMFS_INC) $< -o $@

$(OUT)/obj/tls/%.o: $(MBEDTLS_SRC)/library/%.c
	@mkdir -p $(dir $@)
	$(CC) -c $(TLS_FLAGS) $< -o $@

ifneq ($(SEASONS_C),)
$(SEASONS_O): $(SEASONS_C)
	@mkdir -p $(dir $@)
	$(CC) -c $(RT_FLAGS) $< -o $@
endif

$(OUT)/site/cm0102.js: $(GEN_O) $(RT_O) $(TLS_O) $(SEASONS_O)
	@mkdir -p $(dir $@)
	$(CC) $(LDFLAGS) $(GEN_O) $(RT_O) $(TLS_O) $(SEASONS_O) -o $@
	cp -r $(ROOT)/tools/web/site/* $(OUT)/site/

# Only the page's files (index.html, js), no relink.
.PHONY: site
site:
	@mkdir -p $(OUT)/site
	cp -r $(ROOT)/tools/web/site/* $(OUT)/site/
