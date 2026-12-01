const originalAddEventListener = EventTarget.prototype.addEventListener;

let tracked = [];

export function trackListeners() {
    EventTarget.prototype.addEventListener = function (type, listener, options) {
        tracked.push({ target: this, type, listener, options });

        return originalAddEventListener.call(this, type, listener, options);
    };
}

export function releaseListeners() {
    for (const entry of tracked) {
        entry.target.removeEventListener(entry.type, entry.listener, entry.options);
    }

    tracked = [];
    EventTarget.prototype.addEventListener = originalAddEventListener;
}

export function jsonResponse(body, status = 200) {
    return new Response(JSON.stringify(body), {
        status,
        headers: { 'Content-Type': 'application/json' },
    });
}

export function pointer(type, target, init = {}) {
    target.dispatchEvent(new PointerEvent(type, {
        bubbles: true,
        cancelable: true,
        button: 0,
        pointerId: 1,
        clientX: 24,
        clientY: 24,
        ...init,
    }));
}
