export const weaponLabels = {pistol:'手枪', smg:'冲锋枪', shotgun:'霰弹枪', rocket:'火箭筒'};
export const ammoLabels = {pistol:'手枪弹', smg:'冲锋枪弹', shotgun:'霰弹', rocket:'火箭弹'};

const weapons = {light:'#ebfbdc', shade:'#94c9a6', edge:'#285f49', ink:'#1d4837'};
const coins = {light:'#fff2ad', shade:'#f3bd50', edge:'#75451a', ink:'#603b16'};
const ammo = {
    pistol:{light:'#fff4cc', shade:'#e4b36f', edge:'#875024', ink:'#593721'},
    smg:{light:'#e9faff', shade:'#91cddd', edge:'#32667a', ink:'#245263'},
    shotgun:{light:'#ffeadf', shade:'#eda596', edge:'#924737', ink:'#73382d'},
    rocket:{light:'#f2ecff', shade:'#bdabe6', edge:'#634b8b', ink:'#4c3976'},
};

const icons = {};
const sprites = new Map();
const quantityWidths = new Map();
const spriteWidth = 70, spriteHeight = 52, resolution = 2;
const qtyFont = '700 13px system-ui, sans-serif';
const nameFont = '700 13px "Microsoft YaHei", system-ui, sans-serif';
const url = new URL(import.meta.url);
for (const name of [...Object.keys(weaponLabels), 'rocket-projectile']) {
    const image = new Image();
    const source = new URL(`./weapons/${name}.svg`, url);
    source.search = url.search;
    image.src = source.href;
    icons[name] = image;
}

function shape(ctx, x, y, width, height, radius, fill, stroke) {
    ctx.beginPath();
    ctx.roundRect(x, y, width, height, radius);
    ctx.fillStyle = fill;
    ctx.fill();
    if (stroke) {
        ctx.strokeStyle = stroke;
        ctx.stroke();
    }
}

function gradient(ctx, x0, y0, x1, y1, stops) {
    const fill = ctx.createLinearGradient(x0, y0, x1, y1);
    stops.forEach(([offset, color]) => fill.addColorStop(offset, color));
    return fill;
}

function paletteFor(drop) {
    if (drop.kind === 'coin') return coins;
    if (drop.kind === 'weapon') return weapons;
    return ammo[drop.weapon] || ammo.pistol;
}

function drawPlate(ctx, palette, wide) {
    const w = wide ? 56 : 46;
    const left = -w / 2;
    ctx.lineWidth = 1.5;
    shape(ctx, left, -18, w, 39, 9, palette.edge, '#132c27');
    shape(ctx, left + 1, -20, w - 2, 36, 8,
        gradient(ctx, 0, -20, 0, 17, [[0,palette.light],[0.66,palette.light],[1,palette.shade]]), palette.edge);
    ctx.lineWidth = 1;
    shape(ctx, left + 3.5, -17.5, w - 7, 31, 6, '#ffffff12', '#ffffffa0');
    shape(ctx, -11, 17, 22, 2, 1, palette.shade);
}

function drawWeapon(ctx, image) {
    if (image?.naturalWidth) {
        ctx.drawImage(image, -29, -14, 58, 23.2);
        return;
    }
    // A supply case remains visible even before the weapon art has finished loading.
    ctx.lineWidth = 1.15;
    shape(ctx, -6, -11, 12, 8, 2, '#c6e6cb', '#315946');
    shape(ctx, -15, -7, 30, 17, 4, '#527e64', '#13372b');
    shape(ctx, -15, -2, 30, 2, 0, '#a2c8a7');
    shape(ctx, -3, -4, 6, 6, 1, '#dbefb3', '#234737');
}

function drawCartridge(ctx, x, y, angle, type) {
    const shell = type === 'shotgun';
    const slim = type === 'smg';
    const width = shell ? 9 : slim ? 6.5 : 8;
    const top = slim ? -17 : shell ? -10 : -13;
    const rim = slim ? 13 : 11;
    const tipBase = slim ? -7 : shell ? -10 : -6;
    ctx.save();
    ctx.translate(x, y);
    ctx.rotate(angle);
    ctx.lineWidth = 1.2;
    if (!shell) {
        ctx.beginPath();
        ctx.moveTo(-width / 2, tipBase + 2);
        ctx.quadraticCurveTo(-width / 2, top + (slim ? 3 : 0), 0, top);
        ctx.quadraticCurveTo(width / 2, top + (slim ? 3 : 0), width / 2, tipBase + 2);
        ctx.closePath();
        ctx.fillStyle = gradient(ctx, -width/2, 0, width/2, 0, [[0,'#92522d'],[0.46,'#f8ce9b'],[1,'#a7633e']]);
        ctx.strokeStyle = '#513d32';
        ctx.fill();
        ctx.stroke();
    }
    const casing = gradient(ctx, -width/2, 0, width/2, 0,
        shell ? [[0,'#97362f'],[0.4,'#f88160'],[1,'#b7473e']]
            : [[0,'#a16b27'],[0.42,'#fbe293'],[1,'#ad742c']]);
    shape(ctx, -width/2, tipBase, width, rim-tipBase, 1.4, casing, shell ? '#733529' : '#6c4a26');
    shape(ctx, -width/2-.4, rim-2.5, width+.8, 3.8, 1, '#f1c671', '#785026');
    ctx.restore();
}

function drawAmmo(ctx, type, image) {
    if (type === 'rocket') {
        if (image?.naturalWidth) {
            ctx.save();
            ctx.translate(-1, -3);
            ctx.rotate(-Math.PI / 5);
            ctx.drawImage(image, -21, -8, 42, 16);
            ctx.restore();
        } else {
            drawCartridge(ctx, 0, -2, Math.PI / 5, 'smg');
        }
        return;
    }
    if (type === 'smg') {
        drawCartridge(ctx, -9, -2, -0.29, type);
        drawCartridge(ctx, 0, -3, 0.04, type);
        drawCartridge(ctx, 8, -2, 0.31, type);
        return;
    }
    drawCartridge(ctx, -6, -3, -0.26, type);
    drawCartridge(ctx, 6, -2, 0.27, type);
}

function drawCoin(ctx, x, y, radius, angle, stamp) {
    ctx.save();
    ctx.translate(x, y);
    ctx.rotate(angle);
    ctx.scale(0.89, 1);
    ctx.lineWidth = 1.6;
    const fill = gradient(ctx, 0, -radius, 0, radius, [[0,'#fff5a6'],[0.57,'#ffd663'],[1,'#dc9a30']]);
    ctx.beginPath();
    ctx.arc(-2.5, 0.7, radius, 0, Math.PI * 2);
    ctx.fillStyle = '#ac6a25';
    ctx.strokeStyle = '#623e19';
    ctx.fill();
    ctx.stroke();
    ctx.beginPath();
    ctx.arc(0, 0, radius, 0, Math.PI * 2);
    ctx.fillStyle = fill;
    ctx.strokeStyle = '#774a21';
    ctx.fill();
    ctx.stroke();
    ctx.lineWidth = 1;
    ctx.beginPath();
    ctx.arc(0, 0, radius - 3, 0, Math.PI * 2);
    ctx.strokeStyle = '#a86925';
    ctx.stroke();
    if (stamp) {
        ctx.beginPath();
        ctx.moveTo(0, -7);
        ctx.lineTo(2.3, -2.3);
        ctx.lineTo(7, 0);
        ctx.lineTo(2.3, 2.3);
        ctx.lineTo(0, 7);
        ctx.lineTo(-2.3, 2.3);
        ctx.lineTo(-7, 0);
        ctx.lineTo(-2.3, -2.3);
        ctx.closePath();
        ctx.fillStyle = '#a66325';
        ctx.fill();
    }
    ctx.restore();
}

function spriteFor(drop, palette) {
    const type = drop.kind === 'coin' ? 'coin' : `${drop.kind}:${drop.weapon}`;
    const image = drop.kind === 'weapon' ? icons[drop.weapon]
        : drop.kind === 'ammo' && drop.weapon === 'rocket' ? icons['rocket-projectile'] : null;
    const ready = Boolean(image?.complete && image.naturalWidth);
    const cached = sprites.get(type);
    if (cached?.ready === ready) return cached.canvas;

    const canvas = document.createElement('canvas');
    canvas.width = spriteWidth * resolution;
    canvas.height = spriteHeight * resolution;
    const ctx = canvas.getContext('2d');
    ctx.scale(resolution, resolution);
    ctx.translate(spriteWidth/2, spriteHeight/2);
    ctx.fillStyle = '#142c2840';
    ctx.beginPath();
    ctx.ellipse(0, 21.5, drop.kind === 'weapon' ? 28 : 21, 3.4, 0, 0, Math.PI * 2);
    ctx.fill();
    if (drop.kind === 'coin') {
        drawCoin(ctx, -9, -5, 13.5, -0.37, false);
        drawCoin(ctx, 9, -9, 12.5, 0.33, false);
        drawCoin(ctx, 0, 2, 16, -0.14, true);
    } else {
        const weapon = drop.kind === 'weapon';
        drawPlate(ctx, palette, weapon);
        if (weapon) drawWeapon(ctx, ready ? image : null);
        else drawAmmo(ctx, drop.weapon, ready ? image : null);
    }
    sprites.set(type, {canvas, ready});
    return canvas;
}

function quantityText(drop) {
    if (drop.kind === 'weapon') return drop.amount > 1 ? `×${drop.amount}` : '';
    return `+${drop.amount}`;
}

function drawQuantity(ctx, drop, palette) {
    const quantity = quantityText(drop);
    if (!quantity) return;
    ctx.font = qtyFont;
    ctx.textAlign = 'center';
    ctx.textBaseline = 'middle';
    let w = quantityWidths.get(quantity);
    if (w === undefined) {
        w = Math.ceil(ctx.measureText(quantity).width) + 10;
        if (quantityWidths.size >= 128) quantityWidths.clear();
        quantityWidths.set(quantity, w);
    }
    const x = 20 - w / 2;
    ctx.lineWidth = 1;
    shape(ctx, x, 6, w, 17, 7, '#192e26', palette.light);
    ctx.fillStyle = '#fcfff5';
    ctx.fillText(quantity, 20, 14.5);
}

function drawName(ctx, drop, y, palette) {
    const name = drop.kind === 'coin' ? '金币'
        : (drop.kind === 'weapon' ? weaponLabels : ammoLabels)[drop.weapon];
    if (!name) return;
    ctx.save();
    ctx.translate(drop.x, y);
    ctx.font = nameFont;
    ctx.textAlign = 'center';
    ctx.textBaseline = 'middle';
    ctx.lineWidth = 1;
    const labelWidth = Math.ceil(ctx.measureText(name).width) + 18;
    shape(ctx, -labelWidth/2, -47, labelWidth, 21, 8, '#182f29', palette.shade);
    ctx.fillStyle = palette.light;
    ctx.fillText(name, 0, -36.5);
    ctx.restore();
}

export function drawDrops(ctx, drops, now, player) {
    let nearest = null, nearestDistance = 90 ** 2;
    for (const drop of drops) {
        const distance = (drop.x-player.x) ** 2 + (drop.y-player.y) ** 2;
        // Keep the badge above the floor while using the original pickup point.
        const y = drop.y - 12 + Math.sin(now / 295 + drop.x * 0.09) * 1.7;
        const palette = paletteFor(drop);
        ctx.save();
        ctx.translate(drop.x, y);
        ctx.drawImage(spriteFor(drop, palette), -spriteWidth / 2, -spriteHeight / 2, spriteWidth, spriteHeight);
        drawQuantity(ctx, drop, palette);
        ctx.restore();
        if (distance < nearestDistance) {
            nearest = {drop, y, palette};
            nearestDistance = distance;
        }
    }
    if (nearest) drawName(ctx, nearest.drop, nearest.y, nearest.palette);
}

function distanceSquared(a, b) {
    return (a.x - b.x) ** 2 + (a.y - b.y) ** 2;
}

// Match the server's pickup reach and the small allowance for overlapping items.
export function pickupCluster(drops, player) {
    const nearby = drops.filter(drop => distanceSquared(drop, player) <= 52 ** 2);
    if (!nearby.length) return [];
    return drops.filter(drop => distanceSquared(drop, player) <= 76 ** 2
        && nearby.some(anchor => distanceSquared(drop, anchor) <= 24 ** 2));
}

export function drawBombs(ctx, bombs) {
    for (const {x,y,radius} of bombs) {
        ctx.save();
        ctx.translate(x,y);
        ctx.lineWidth = 1.5;
        ctx.strokeStyle = '#b63f31';
        ctx.fillStyle = '#f6b89f5c';
        ctx.beginPath();
        ctx.arc(0,0,radius+5,0,Math.PI*2);
        ctx.fill();
        ctx.stroke();
        shape(ctx,-5,-radius-5,10,7,2,'#e88a54','#653e2e');
        ctx.beginPath();
        ctx.arc(0,0,radius,0,Math.PI*2);
        ctx.fillStyle = '#313a37';
        ctx.strokeStyle = '#fff0da';
        ctx.fill();
        ctx.stroke();
        ctx.fillStyle = '#fff0cf';
        ctx.textAlign = 'center';
        ctx.textBaseline = 'middle';
        ctx.font = '800 16px system-ui,sans-serif';
        ctx.fillText('!',0,1);
        ctx.restore();
    }
}
