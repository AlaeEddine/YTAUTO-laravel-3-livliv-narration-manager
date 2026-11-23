/**
 * Logo animation scene.
 *
 * Draws the sanitized SVG on a canvas with one of four entrance
 * animations and pushes JPEG frames to the headless capture
 * (window.__onFrame), exactly like the avatar scene. Opened directly in a
 * browser it simply previews the animation.
 */
const data = JSON.parse(document.getElementById('render-data').textContent);
const canvas = document.getElementById('stage');
const ctx = canvas.getContext('2d');
const status = document.getElementById('render-status');
const startButton = document.getElementById('start');
const W = canvas.width;
const H = canvas.height;
const FPS = Math.max(1, data.fps || 30);
const SECONDS = Math.max(0.5, data.seconds || 4);
const TOTAL = Math.max(1, Math.round(FPS * SECONDS));

const clamp = (value) => Math.max(0, Math.min(1, value));
const easeOutCubic = (t) => 1 - Math.pow(1 - t, 3);
const easeOutBack = (t) => {
    const c = 1.70158;
    return 1 + (c + 1) * Math.pow(t - 1, 3) + c * Math.pow(t - 1, 2);
};
const easeInOutSine = (t) => -(Math.cos(Math.PI * t) - 1) / 2;

let logoImage = null;

function paintBackdrop() {
    const gradient = ctx.createLinearGradient(0, 0, W, H);
    gradient.addColorStop(0, '#0f1b2d');
    gradient.addColorStop(1, data.background || '#0b1220');
    ctx.fillStyle = gradient;
    ctx.fillRect(0, 0, W, H);

    const glowColor = (data.palette && data.palette[0]) || '#19c6b5';
    const glow = ctx.createRadialGradient(W / 2, H / 2, 0, W / 2, H / 2, W * 0.62);
    glow.addColorStop(0, hexToRgba(glowColor, 0.24));
    glow.addColorStop(1, hexToRgba(glowColor, 0));
    ctx.fillStyle = glow;
    ctx.fillRect(0, 0, W, H);
}

function hexToRgba(hex, alpha) {
    const match = /^#([0-9a-f]{6})$/i.exec(hex || '');

    if (!match) {
        return 'rgba(25,198,181,' + alpha + ')';
    }

    const value = parseInt(match[1], 16);

    return 'rgba(' + ((value >> 16) & 255) + ',' + ((value >> 8) & 255) + ',' + (value & 255) + ',' + alpha + ')';
}

function drawLogo(t, options) {
    ctx.save();
    ctx.globalAlpha = options.alpha;
    ctx.translate(W / 2 + (options.x || 0), H / 2 + (options.y || 0));
    ctx.scale(options.scale, options.scale);

    if (options.clip !== undefined) {
        ctx.beginPath();
        ctx.rect(-W / 2, -H / 2, W * options.clip, H);
        ctx.clip();
    }

    const size = Math.min(W, H) * 0.64;
    ctx.drawImage(logoImage, -size / 2, -size / 2, size, size);
    ctx.restore();
}

function renderFrame(index) {
    const t = index / TOTAL;

    paintBackdrop();

    switch (data.animation) {
        case 'pulse': {
            const enter = clamp(t * 3.5);
            const breathe = 1 + 0.045 * Math.sin(t * Math.PI * 4);
            drawLogo(t, { alpha: enter, scale: 0.92 + 0.08 * enter + (breathe - 1) * enter });
            break;
        }
        case 'slide': {
            const enter = easeOutCubic(clamp(t * 2.2));
            drawLogo(t, { alpha: clamp(t * 3.2), y: (1 - enter) * H * 0.22, scale: 1 });
            break;
        }
        case 'zoom': {
            const enter = clamp(t * 2.6);
            const scale = 0.55 + 0.45 * easeOutBack(enter);
            drawLogo(t, { alpha: clamp(t * 3), scale });
            break;
        }
        case 'reveal':
        default: {
            const enter = easeInOutSine(clamp(t * 1.7));
            drawLogo(t, { alpha: clamp(t * 4), clip: Math.max(0.001, enter), scale: 1 });
            break;
        }
    }
}

async function captureFrames() {
    for (let index = 0; index < TOTAL; index++) {
        renderFrame(index);

        const base64 = canvas.toDataURL('image/jpeg', 0.92).split(',')[1];
        await window.__onFrame(base64, index);

        if (index % 10 === 0) {
            status.textContent = 'frame ' + (index + 1) + ' / ' + TOTAL;
        }

        await new Promise((resolve) => requestAnimationFrame(resolve));
    }

    status.textContent = 'done (' + TOTAL + ' frames)';
    window.__renderDone({ frames: TOTAL, fps: FPS, seconds: SECONDS });
}

function preview() {
    let frame = 0;
    const tick = () => {
        renderFrame(frame % TOTAL);
        frame++;
        requestAnimationFrame(tick);
    };

    status.textContent = 'preview';
    tick();
}

async function start() {
    startButton.disabled = true;

    try {
        await new Promise((resolve, reject) => {
            logoImage = new Image();
            logoImage.onload = resolve;
            logoImage.onerror = () => reject(new Error('SVG could not be decoded'));
            logoImage.src = 'data:image/svg+xml;charset=utf-8,' + encodeURIComponent(data.svg);
        });
    } catch (error) {
        status.textContent = error.message;
        window.__renderError?.(error.message);
        return;
    }

    if (typeof window.__onFrame !== 'function') {
        preview();
        return;
    }

    try {
        await captureFrames();
    } catch (error) {
        status.textContent = error.message;
        window.__renderError?.(error.message);
    }
}

window.startRender = start;
startButton.addEventListener('click', start);
