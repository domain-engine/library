#!/usr/bin/env python3
"""
Requests a SmokeApp worker serves one after another, and two at once; asserts on the messages each request dispatched.

Usage: check.py <base URL> <runtime> <concurrent: serialized|interleaved>
  serialized  — the worker serves one request at a time (RoadRunner, FrankenPHP): a shared adapter is safe;
  interleaved — coroutines of one worker overlap (Swoole): only an adapter per request is safe.
Exits non-zero when a check fails.
"""
import json
import sys
import threading
import urllib.error
import urllib.request

BASE, RUNTIME, CONCURRENT = sys.argv[1], sys.argv[2], sys.argv[3]
failures = 0


def get(path: str) -> tuple[int, dict]:
    try:
        with urllib.request.urlopen(BASE + path, timeout=10) as response:
            return response.status, json.load(response)
    except urllib.error.HTTPError as error:
        return error.code, json.load(error)


def check(name: str, ok: bool, detail: object = '') -> None:
    global failures
    failures += not ok
    print(f"  {'PASS' if ok else 'FAIL'}  {name}" + ('' if ok else f'  →  {detail}'))


def dispatched(path: str, status: int = 200) -> tuple[list, dict]:
    code, body = get(path)
    if code != status:
        check(f'{path} answers {status}', False, (code, body))
    return body.get('dispatched', []), body


print(f'{RUNTIME} at {BASE}')

_, first = dispatched('/info')
_, second = dispatched('/info')
check('one worker serves request after request', first['pid'] == second['pid'] and second['served'] == first['served'] + 1,
      (first, second))

messages, _ = dispatched('/place?order=o1&quantity=2')
check('a persistent process starts and waits in the store', messages == ['RequestBankTransfer(o1)'], messages)

code, body = get('/place?order=o1&quantity=5')
check('a second start of the waiting process is refused', code == 409 and 'already stored' in body['error'], (code, body))

messages, _ = dispatched('/receive?order=o1')
check('a later request continues the stored process', messages == ['ReserveStock(o1, 2)'], messages)

messages, _ = dispatched('/receive?order=o1')
check('the step delivered again after the end is ignored', messages == [], messages)

code, body = get('/fail?order=o2')
check('a failing request answers 500', code == 500 and 'Payment provider unavailable' in body['error'], (code, body))

messages, _ = dispatched('/stray?order=o2')
check('the failed request left no process behind for the next', messages == [], messages)

messages, _ = dispatched('/place?order=o3&quantity=1')
check('the worker keeps serving after the failure', messages == ['RequestBankTransfer(o3)'], messages)


def concurrently(adapter: str) -> dict[str, tuple[int, dict]]:
    results: dict[str, tuple[int, dict]] = {}

    def request(order: str) -> None:
        results[order] = get(f'/slow?order={order}&adapter={adapter}')

    threads = [threading.Thread(target=request, args=(order,)) for order in ('a', 'b')]
    for thread in threads:
        thread.start()
    for thread in threads:
        thread.join()
    return results


def completed(order: str, result: tuple[int, dict]) -> bool:
    code, body = result
    return code == 200 and body['dispatched'] == [f'ReserveStock({order}, 1)', f'ChargePayment({order})', f'ShipOrder({order})']


results = concurrently('request')
check('concurrent requests on an adapter each both complete', all(completed(order, result) for order, result in results.items()),
      results)

results = concurrently('shared')
if CONCURRENT == 'serialized':
    check('concurrent requests are served one at a time, so a shared adapter is safe',
          all(completed(order, result) for order, result in results.items()), results)
else:
    check('concurrent coroutines mix up the processes of a shared adapter (the documented hazard)',
          not all(completed(order, result) for order, result in results.items()), results)
    print('        ' + '; '.join(f"{order}: {code} {body.get('dispatched', body.get('error'))}" for order, (code, body) in sorted(results.items())))

print(f'{RUNTIME}: ' + ('all checks passed' if failures == 0 else f'{failures} check(s) failed'))
sys.exit(1 if failures else 0)
