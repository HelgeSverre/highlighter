# Build a small C project: objects under build/, one binary, tests and install.
CC ?= cc
CFLAGS += -Wall -Wextra -std=c11
PREFIX := /usr/local
VERSION != git describe --tags 2>/dev/null || echo dev
export BUILD_DIR = build

SRC := $(wildcard src/*.c)
OBJ := $(patsubst src/%.c,$(BUILD_DIR)/%.o,$(SRC))
DEPS = ${OBJ:.o=.d}
BIN := $(BUILD_DIR)/hello

ifeq ($(DEBUG),1)
override CFLAGS += -g -O0
else
CFLAGS += -O2
endif

define banner
	@echo "==> $(1) ($(VERSION))"
endef

.PHONY: all clean test install
all: $(BIN)

$(BIN): $(OBJ)
	$(call banner,link)
	$(CC) $(LDFLAGS) -o $@ $^

$(BUILD_DIR)/%.o: src/%.c | $(BUILD_DIR)
	$(CC) $(CFLAGS) -MMD -c $< -o $@
$(BUILD_DIR): ; @mkdir -p $@

test: $(BIN)
	@for t in tests/*.sh; do \
		echo "running $$t"; \
		sh "$$t" "$(BIN)" || exit 1; \
	done

install: all
	install -m 755 $(BIN) "$(DESTDIR)$(PREFIX)/bin/hello"

clean:
	-rm -rf $(BUILD_DIR)
-include $(DEPS)
