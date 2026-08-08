"""Pub/sub en memoria para el streaming de logs de cada job por WebSocket."""

import asyncio

_subscribers: dict[str, set[asyncio.Queue]] = {}


def subscribe(job_id: str) -> asyncio.Queue:
    queue: asyncio.Queue = asyncio.Queue()
    _subscribers.setdefault(job_id, set()).add(queue)
    return queue


def unsubscribe(job_id: str, queue: asyncio.Queue) -> None:
    subs = _subscribers.get(job_id)
    if not subs:
        return
    subs.discard(queue)
    if not subs:
        _subscribers.pop(job_id, None)


def broadcast(job_id: str, message: dict) -> None:
    for queue in _subscribers.get(job_id, ()):
        queue.put_nowait(message)
