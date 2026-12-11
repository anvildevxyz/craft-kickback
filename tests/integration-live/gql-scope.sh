#!/usr/bin/env bash
#
# Live regression test for #17: each Kickback GraphQL query needs its
# `kickback.<type>:read` scope.
#
# Before the fix, a token whose schema had no Kickback scope could read every
# affiliate, commission, payout and referral, and the public schema could read
# inactive affiliates through `kickbackAffiliate(id:)`.
#
# Prerequisites: DDEV running, GraphQL enabled, and a GraphQL token whose
# schema has NO Kickback scope. The public-schema checks run only when the
# public schema has kickback.affiliates:read and an inactive affiliate exists.
# Usage (from the Craft project root):
#   KICKBACK_NO_SCOPE_TOKEN=<token> bash plugins/craft-kickback-dev/tests/integration-live/gql-scope.sh
#
set -uo pipefail
BASE="${KICKBACK_BASE:-https://craft-plugin-dev.ddev.site}"
TOKEN="${KICKBACK_NO_SCOPE_TOKEN:?Set KICKBACK_NO_SCOPE_TOKEN to a token whose schema has no Kickback scope}"
PASS=0; FAIL=0
ok(){ echo "  ✓ $1"; PASS=$((PASS+1)); }
bad(){ echo "  ✗ $1"; FAIL=$((FAIL+1)); }
q(){ ddev mysql -N -e "$1" 2>/dev/null; }

# gql <query> [token] → prints the JSON response
gql(){
  local hdr=()
  [ -n "${2:-}" ] && hdr=(-H "Authorization: Bearer $2")
  curl -sk ${hdr[@]+"${hdr[@]}"} -H 'Content-Type: application/json' "$BASE/actions/graphql/api" \
    -d "$(python3 -c 'import json,sys;print(json.dumps({"query":sys.argv[1]}))' "$1")"
}
has_data(){ python3 -c "import json,sys;d=json.loads(sys.argv[1]);v=(d.get('data') or {}).get(sys.argv[2]);sys.exit(0 if v else 1)" "$1" "$2" 2>/dev/null; }
cannot_query(){ python3 -c "import json,sys;d=json.loads(sys.argv[1]);m=' '.join(e.get('message','') for e in d.get('errors',[]));sys.exit(0 if 'Cannot query field \"'+sys.argv[2]+'\"' in m else 1)" "$1" "$2" 2>/dev/null; }

# Craft caches GraphQL results. A result cached before the fix would hide it.
ddev exec php craft invalidate-tags/graphql >/dev/null 2>&1

echo "════════ #17 schema without a Kickback scope ════════"
for field in kickbackAffiliates kickbackPrograms kickbackReferrals kickbackCommissions kickbackPayouts kickbackAffiliateGroups kickbackCommissionRules; do
  r=$(gql "{ $field(limit: 1) { id } }" "$TOKEN")
  if cannot_query "$r" "$field"; then ok "$field is not in the schema"; else bad "$field: $(cut -c1-120 <<<"$r")"; fi
done
for field in kickbackAffiliate kickbackProgram kickbackReferral kickbackCommission kickbackPayout kickbackAffiliateGroup kickbackCommissionRule; do
  r=$(gql "{ $field { id } }" "$TOKEN")
  if cannot_query "$r" "$field"; then ok "$field is not in the schema"; else bad "$field: $(cut -c1-120 <<<"$r")"; fi
done

echo "════════ #17 public schema ════════"
PUBLIC_SCOPE=$(q "SELECT scope FROM gqlschemas WHERE isPublic=1 LIMIT 1;")
INACTIVE=$(q "SELECT id FROM kickback_affiliates WHERE status <> 'active' LIMIT 1;")
ACTIVE=$(q "SELECT id FROM kickback_affiliates WHERE status = 'active' LIMIT 1;")
if [[ "$PUBLIC_SCOPE" != *kickback.affiliates:read* || -z "$INACTIVE" || -z "$ACTIVE" ]]; then
  echo "  - skipped: the public schema needs kickback.affiliates:read, and both an active and an inactive affiliate must exist"
else
  r=$(gql "{ kickbackAffiliate(id: $INACTIVE) { id } }")
  if [[ "$r" == '{"data":{"kickbackAffiliate":null}}' ]]; then ok "inactive affiliate $INACTIVE is hidden"; else bad "inactive affiliate $INACTIVE: $(cut -c1-120 <<<"$r")"; fi
  r=$(gql "{ kickbackAffiliate(id: $ACTIVE) { id } }")
  if has_data "$r" kickbackAffiliate; then ok "active affiliate $ACTIVE is visible (positive control)"; else bad "active affiliate $ACTIVE: $(cut -c1-120 <<<"$r")"; fi
  r=$(gql "{ kickbackAffiliates(limit: 1) { id } }")
  if has_data "$r" kickbackAffiliates; then ok "kickbackAffiliates still works with the scope (positive control)"; else bad "kickbackAffiliates: $(cut -c1-120 <<<"$r")"; fi
fi

echo
echo "passed: $PASS  failed: $FAIL"
[ "$FAIL" -eq 0 ]
