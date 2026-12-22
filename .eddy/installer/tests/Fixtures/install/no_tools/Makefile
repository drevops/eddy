SHELL=/bin/bash

# Windows has no '/bin/bash', so make there finds 'bash' on PATH, such as
# the one Git for Windows installs, instead of running recipes in 'cmd.exe'.
# Make on Windows runs a recipe line without shell characters directly,
# which cannot execute the 'vendor/bin' scripts, so PHP runs them there.
ifeq ($(OS),Windows_NT)
SHELL := bash.exe
TOOLING := php vendor/bin
else
TOOLING := vendor/bin
endif
unexport TOOLING

# Load variables from .env if present and export them to recipe shells. The
# leading '-' on -include suppresses errors when the file does not exist.
# Each .env variable that the shell sets to a non-empty value is made
# 'override' first, so its .env assignment is ignored.
$(foreach v,$(shell sed -n 's/^ *\([A-Za-z0-9_]*\)=.*/\1/p' .env 2>/dev/null),$(if $(value $v),$(eval override $v := $$(value $v))))
-include .env
export

# Resolve a relative TMPDIR to an absolute path so build/-dir tools (which
# chdir into build) can still find it. No-op when unset or already absolute.
ifdef TMPDIR
export TMPDIR := $(abspath $(TMPDIR))
endif

# Resolve the site URL through the shared `eddy-info` resolver so `drush`
# reports the same tunnel-aware URL as start, provision, login, and info
# (see resolve_site_url() in vendor/drevops/eddy-tooling/src/helpers.php).
# Lazy `=` so the probe runs only when the recipes that expand it are invoked.
DRUSH = build/vendor/bin/drush -l "$(shell vendor/bin/eddy-info site-url)"
# Recipes expand $(DRUSH) themselves. Exported, it would run the probe for
# every recipe, including the one that installs the tooling.
unexport DRUSH

# Test environment exported to every recipe (see the blanket `export` above),
# matching what the ahoy entrypoint exports for every command, so `make
# test*` runs against the same base URL, database, and browser-output
# directory as `ahoy test*`. The webserver host and port fall back to their
# defaults only inside the URL: an exported default port would stop `start`
# from discovering a free one. The URL names 127.0.0.1 for a server bound to
# 0.0.0.0, because Windows refuses a connection to 0.0.0.0.
EXTENSION_NAME = $(shell basename -s .info.yml -- ./*.info.yml)
SIMPLETEST_BASE_URL = http://$(patsubst 0.0.0.0,127.0.0.1,$(or $(WEBSERVER_HOST),localhost)):$(or $(WEBSERVER_PORT),8000)
SIMPLETEST_DB = sqlite://localhost/drupal_test_$(EXTENSION_NAME).sqlite
BROWSERTEST_OUTPUT_DIRECTORY = $(CURDIR)/.logs/browser_output

define title
	@echo -e "\n\033[36m$(1)\033[0m"
endef

TARGETS := assemble build debug debug-off debug-on delete describe destroy drush eject help info lint lint-fix login provision reset start stop test tooling xdebug xdebug-off xdebug-on
.PHONY: $(TARGETS)

help:
	@echo "COMMANDS"
	@echo "========"
	@echo "build                      - Build or rebuild the project."
	@echo "assemble                   - Assemble a codebase using project code and all required dependencies."
	@echo "debug                      - Enable PHP XDebug step-debugging for the development server (aliases: debug-on, xdebug, xdebug-on)."
	@echo "drush                      - Run Drush command."
	@echo "eject                      - Copy files of the tooling into the project, to change them there."
	@echo "info                       - Print a read-only summary of the current environment (alias: describe)."
	@echo "lint                       - Check coding standards for violations."
	@echo "lint-fix                   - Fix violations in coding standards."
	@echo "login                      - Login to a website."
	@echo "provision                  - Provision application within assembled codebase."
	@echo "reset                      - Reset project to the default state (aliases: delete, destroy)."
	@echo "start                      - Start development environment (aliases: debug-off, xdebug-off)."
	@echo "stop                       - Stop development environment."
	@echo "test                       - Run all tests."

# Every target that runs a tooling command installs the tooling first, except
# `reset`, which still cleans up when the install fails. Progress goes to
# stderr, so a captured target output holds only the target's own.
assemble build debug drush eject info login provision start stop: tooling

tooling:
	@./scripts/eddy-tooling >&2

build:
	$(MAKE) assemble
	$(MAKE) start
	$(MAKE) provision

assemble:
	$(TOOLING)/eddy-assemble

start:
	$(TOOLING)/eddy-start

stop:
	$(TOOLING)/eddy-stop

info:
	@$(TOOLING)/eddy-info

# Enable PHP XDebug step-debugging by restarting the PHP server with
# `-d xdebug.mode=debug -d xdebug.start_with_request=yes`. State is
# probed by `info xdebug`, which inspects the running server's command
# line. Run `make start` to disable.
debug:
	@[ "$$(vendor/bin/eddy-info xdebug)" = "enabled" ] && echo "XDebug is already enabled. Run 'make start' to disable." || \
		(XDEBUG=1 vendor/bin/eddy-start && [ "$$(vendor/bin/eddy-info xdebug)" = "enabled" ] && echo "Enabled XDebug. Run 'make start' to disable." || (echo "Failed to enable XDebug." && exit 1))

# Make has no native command aliases - the alias targets declare `debug` as
# their sole prerequisite, so running e.g. `make xdebug` executes the `debug`
# recipe via the prerequisite chain.
debug-on xdebug xdebug-on: debug

# Mirror the ahoy `start` aliases. `make debug-off` runs the `start` recipe
# via the prerequisite chain, which restarts without XDebug.
debug-off xdebug-off: start

# DDEV uses `describe` for the equivalent of our `info`. Add the alias so
# developers coming from DDEV find a familiar verb.
describe: info

# Lando uses `destroy` and DDEV uses `delete` for what our `reset` does.
delete destroy: reset

drush:
	$(DRUSH) $(RUN_ARGS)

eject:
	@$(TOOLING)/eddy-eject $(RUN_ARGS)

login:
	@$(TOOLING)/eddy-login

provision:
	$(TOOLING)/eddy-provision

lint:

lint-fix:

# The test targets that pass their arguments to PHPUnit.
TEST_TARGETS := test

quote = '$(subst ','\'',$(1))'
reverse = $(if $(1),$(call reverse,$(wordlist 2,$(words $(1)),$(1))) $(firstword $(1)))

# `make drush`, `make eject` and the test targets pass their arguments to
# Drush, `eddy-eject` or PHPUnit. Make reads each argument as a goal, or as a
# variable when it holds `=`.
RUN_ARGS :=
ifneq (,$(filter $(firstword $(MAKECMDGOALS)),drush eject $(TEST_TARGETS)))
  RUN_GOALS := $(wordlist 2,$(words $(MAKECMDGOALS)),$(MAKECMDGOALS))
  # MAKEOVERRIDES lists the variables in reverse order. A value that holds a
  # space adds words that name no variable, so the origin check excludes them.
  RUN_VARIABLES := $(foreach word,$(call reverse,$(MAKEOVERRIDES)),$(firstword $(subst =, ,$(word))))
  # Only a variable named like an option is an argument, so `DEBUG=1` stays a
  # make variable.
  RUN_OPTIONS := $(foreach name,$(filter -%,$(RUN_VARIABLES)),$(if $(filter command line,$(origin $(name))),$(name)))
  RUN_ARGS := $(foreach goal,$(RUN_GOALS),$(call quote,$(goal))) $(foreach name,$(RUN_OPTIONS),$(call quote,$(name)=$(value $(name))))
  # Make runs every goal, so an argument that names a target would run it.
  RUN_CONFLICTS := $(filter-out $(firstword $(MAKECMDGOALS)),$(filter $(TARGETS),$(RUN_GOALS)))
  ifneq (,$(RUN_CONFLICTS))
    $(error '$(firstword $(RUN_CONFLICTS))' is a target of this Makefile, so make would run it too. To pass it as an option value, join the option and the value with '=', such as '--filter=$(firstword $(RUN_CONFLICTS))')
  endif
  # The arguments have no rule, so make runs this empty recipe for them.
  .DEFAULT: ; @:
endif

test:

reset:
	vendor/bin/eddy-stop > /dev/null 2>&1 || true
	chmod -Rf 777 build .logs > /dev/null 2>&1 || true
	rm -Rf build > /dev/null 2>&1 || true
	rm -Rf .logs > /dev/null 2>&1 || true
	rm -Rf vendor > /dev/null 2>&1 || true

.DEFAULT_GOAL := build
