#!/bin/bash
# Puts one third-party API back in the state the tier 6 tasks expect: restart (its state is in memory), wait for the
# first 200, seed over HTTP, check the result. Any surprise is a non-zero exit, which stops the batch.
case ${1:-} in
  orders) container=third-party-orders; base=${EVAL_ORDERS_URL:-http://127.0.0.1:18401}; health=/orders ;;
  petstore) container=third-party-petstore; base=${EVAL_PETSTORE_URL:-http://127.0.0.1:18500}; health=/api/v3/openapi.json ;;
  employees) container=third-party-spring; base=${EVAL_EMPLOYEES_URL:-http://127.0.0.1:18400}; health=/employees ;;
  *) echo "usage: reset.sh orders|petstore|employees" >&2; exit 2 ;;
esac

fail() { echo "reset $container: $1" >&2; exit 1; }
status() { curl -s -o /dev/null -m 10 -w '%{http_code}' "$@"; }
expect() { # wanted-status description curl-args...
  local wanted=$1 what=$2 got; shift 2
  got=$(status "$@")
  [ "$got" = "$wanted" ] || fail "$what answered $got, expected $wanted"
}
state() { # what the API holds now, one resource per line, must equal stdin
  local wanted actual; wanted=$(cat); actual=$("$@")
  [ "$actual" = "$wanted" ] || fail "unexpected state:
$actual"
}

docker restart "$container" >/dev/null || fail "docker restart failed"
for _ in $(seq 1 60); do
  [ "$(status "$base$health")" = 200 ] && break
  sleep 1
done
[ "$(status "$base$health")" = 200 ] || fail "no 200 on $health after 60 s"

orders() { curl -s -m 10 -H 'Accept: application/hal+json' "$base/orders" | grep -o '"id":[0-9]*,"description":"[^"]*","status":"[A-Z_]*"'; }
pets() {
  for s in available pending sold; do
    curl -s -m 10 "$base/api/v3/pet/findByStatus?status=$s" | grep -o '"name":"[^"]*","photoUrls"' | cut -d'"' -f4 | sort | sed "s/^/$s /"
  done
}
employees() { curl -s -m 10 -H 'Accept: application/hal+json' "$base/employees" | grep -o '"id":[0-9]*,"firstName":"[^"]*","lastName":"[^"]*","role":"[^"]*"'; }

case $1 in
  orders)
    # Ids follow the creation order: 3 to 10 after the two the application seeds.
    for description in 'Standing desk' 'Mechanical keyboard' 'Headphones' 'Docking station' 'Office chair' 'Webcam' 'Monitor arm' 'Laptop sleeve'; do
      expect 201 "POST /orders ($description)" -X POST "$base/orders" -H 'Content-Type: application/json' -d "{\"description\":\"$description\"}"
    done
    for id in 4 8; do expect 200 "PUT /orders/$id/complete" -X PUT "$base/orders/$id/complete"; done
    for id in 6 9; do expect 200 "DELETE /orders/$id/cancel" -X DELETE "$base/orders/$id/cancel"; done
    state orders <<'STATE'
"id":1,"description":"MacBook Pro","status":"COMPLETED"
"id":2,"description":"iPhone","status":"IN_PROGRESS"
"id":3,"description":"Standing desk","status":"IN_PROGRESS"
"id":4,"description":"Mechanical keyboard","status":"COMPLETED"
"id":5,"description":"Headphones","status":"IN_PROGRESS"
"id":6,"description":"Docking station","status":"CANCELLED"
"id":7,"description":"Office chair","status":"IN_PROGRESS"
"id":8,"description":"Webcam","status":"COMPLETED"
"id":9,"description":"Monitor arm","status":"CANCELLED"
"id":10,"description":"Laptop sleeve","status":"IN_PROGRESS"
STATE
    ;;
  petstore)
    # One sold pet is seeded; two more make deleting the sold ones a batch. The form update refuses a request without the name.
    expect 200 'POST /pet/4 (sold)' -X POST "$base/api/v3/pet/4?name=Dog%201&status=sold"
    expect 200 'POST /pet/9 (sold)' -X POST "$base/api/v3/pet/9?name=Lion%203&status=sold"
    state pets <<'STATE'
available Cat 1
available Cat 2
available Lion 1
available Lion 2
available Rabbit 1
pending Cat 3
pending Dog 3
sold Dog 1
sold Dog 2
sold Lion 3
STATE
    ;;
  employees)
    state employees <<'STATE'
"id":1,"firstName":"Frodo","lastName":"Baggins","role":"ring bearer"
"id":2,"firstName":"Bilbo","lastName":"Baggins","role":"burglar"
STATE
    ;;
esac
echo "reset $1 ok"
