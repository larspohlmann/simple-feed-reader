#!/usr/bin/env bash
# Framework check gate (#2809): a git commit that brings a design spec without a "## Framework check"
# section, holding an **Installed:** and a **Not installed:** line, is denied. PreToolUse on Bash.
# Specs dated before 2026-12-09 predate the rule and pass. The checkout is the hook's cwd, or the
# directory a leading `cd <dir> &&` or `git -C <dir>` names.
set -u

input=$(cat)
command=$(jq -r '.tool_input.command // ""' <<<"$input")
checkout=$(jq -r '.cwd // ""' <<<"$input")
checkout=${checkout:-${CLAUDE_PROJECT_DIR:-.}}
first_rule_date=2026-12-09
specs_dir=docs/superpowers/specs/

at_command_start="(^|[;&|(])[[:space:]]*([^;&|\"']*[[:space:]])?"
grep -Eq "${at_command_start}git([[:space:]]+-[^[:space:]]+([[:space:]]+[^-;&|[:space:]][^;&|[:space:]]*)?)*[[:space:]]+commit([[:space:]]|\$|[;&|)])" \
    <<<"$command" || exit 0

named_dir=$(sed -nE 's/^[[:space:]]*cd[[:space:]]+([^;&|[:space:]]+)[[:space:]]*&&.*/\1/p; s/.*git[[:space:]]+-C[[:space:]]+([^;&|[:space:]]+).*/\1/p' <<<"$command" | head -1)
if [ -n "$named_dir" ]; then
    case "$named_dir" in /*) checkout=$named_dir ;; *) checkout=$checkout/$named_dir ;; esac
fi
git -C "$checkout" rev-parse --show-toplevel >/dev/null 2>&1 || exit 0
checkout=$(git -C "$checkout" rev-parse --show-toplevel)

staged=$(git -C "$checkout" diff --cached --name-only --diff-filter=AM -- "$specs_dir")
changed=$(git -C "$checkout" diff --name-only --diff-filter=M -- "$specs_dir")

spec_text() {
    if grep -qxF "$1" <<<"$staged"; then git -C "$checkout" show ":$1"; else cat "$checkout/$1"; fi
}

has_framework_check() {
    awk '/^## /{inside = ($0 ~ /^## Framework check[[:space:]]*$/); label = ""; next}
        !inside {next}
        /^[-*]?[[:space:]]*\*\*(Not installed|Installed):\*\*/ {
            label = ($0 ~ /Not installed/) ? "uninstalled" : "installed"
            sub(/^[-*]?[[:space:]]*\*\*(Not installed|Installed):\*\*/, "")
        }
        label != "" && /[^[:space:]]/ {answered[label] = 1}
        END {exit !(answered["installed"] && answered["uninstalled"])}'
}

missing=""
while IFS= read -r spec; do
    case "$spec" in *.md) ;; *) continue ;; esac
    spec_date=$(basename "$spec" | grep -Eo '^[0-9]{4}-[0-9]{2}-[0-9]{2}') || continue
    [[ "$spec_date" < "$first_rule_date" ]] && continue
    spec_text "$spec" | has_framework_check || missing+="${missing:+, }$spec"
done < <(printf '%s\n%s\n' "$staged" "$changed" | grep -v '^$' | sort -u)

[ -n "$missing" ] || exit 0
jq -n --arg missing "$missing" '{hookSpecificOutput: {hookEventName: "PreToolUse", permissionDecision: "deny", permissionDecisionReason: (
    "Framework check gate (#2809): " + $missing + " has no complete \"## Framework check\" section. "
    + "Add one with an **Installed:** line (Symfony components and bundles already in the project that "
    + "could do this, checked via Context7 and bin/console: using X, or why X does not fit) and a "
    + "**Not installed:** line (components or bundles that would simplify the task, offered to the user "
    + "with their cost, never installed unasked). See CLAUDE.md \"Framework first\".")}}'
exit 0
