/* NEXUS Arcade – Anprobe der Spiel-Looks
   ----------------------------------------------------------------------------
   Zeichnet die Anprobe für jedes Spiel mit Farb-Looks:
     - Canvas-Spiele (Flattervogel, Schlange, Stack Tower, Pong) mit eigenen
       Renderern und denselben Formeln wie in games/<spiel>/game.js
     - DOM-Spiele über --look-*-Variablen und die Szenen-CSS look-try.css
   Die Warnmatrix und Prüfwerte kommen vom Server (data-look-preview); dieses
   Skript zeichnet/aktualisiert nur Bild, Status, Prüfwerte und Adresse. */
(function (root) {
  'use strict';

  var VW = 360;
  var VH = 640;
  var COS30 = 0.8660254;
  var SIN30 = 0.5;
  var BASE_SCALE = 0.22;
  var SCENE_BLOCK_H = 520;
  var SCENE_LEVEL = 4; // Grundblock + 3 gelegte Blöcke, darüber schwebt der nächste
  var SCENE_SEED = 7;
  var SCENE_WIDEST = 1300;

  var STACK_DEFAULT = {
    block_hue_shift: 0,
    block_saturation: 1,
    sky_inner: '#5fd0ff',
    sky_mid: '#2aa7ee',
    sky_outer: '#0b3d91'
  };
  var FLAPPY_DEFAULT = {
    sky_top: '#0b1026', sky_mid: '#17324d', sky_bottom: '#0f2d1f',
    pipe_body: '#2f9e58', pipe_cap: '#267a45',
    ground: '#14301f', ground_edge: '#1d4a2f',
    bird_body: '#fde047', bird_belly: '#f59e0b', bird_eye: '#0b1026', bird_beak: '#fb923c'
  };
  var SNAKE_DEFAULT = {
    snake_light: '#a7f3d0', snake_mid: '#4ade80', snake_dark: '#22c55e',
    snake_head: '#86efac', snake_outline: '#14532d',
    food_light: '#fca5a5', food_body: '#ef4444', food_dark: '#991b1b',
    food_stem: '#78350f', food_leaf: '#4ade80',
    board_sky_top: '#071b14', board_sky_mid: '#0a241a', board_sky_bottom: '#04120d',
    board_bg: 'rgba(4, 26, 18, .92)', board_check: 'rgba(134, 239, 172, .035)',
    board_line: 'rgba(134, 239, 172, .055)', board_wall: 'rgba(74, 222, 128, .32)'
  };
  var PONG_DEFAULT = {
    board_bg: '#0b1220', board_line: '#2a3b55', board_edge: '#334155',
    paddle_left: '#34d399', paddle_right: '#fbbf24', paddle_edge: '#0b1220',
    ball: '#f8fafc', ball_edge: '#0b1220'
  };
  var CANVAS_DEFAULTS = {
    stack: STACK_DEFAULT, flappy: FLAPPY_DEFAULT, snake: SNAKE_DEFAULT, pong: PONG_DEFAULT
  };
  var HEX = /^#[0-9a-f]{6}$/i;
  var RGBA = /^rgba?\(\s*[0-9.]+\s*,\s*[0-9.]+\s*,\s*[0-9.]+\s*(,\s*[0-9.]+\s*)?\)$/i;

  function clamp(value, low, high) {
    return Math.max(low, Math.min(high, value));
  }

  function numberOr(value, fallback) {
    var n = Number(value);
    return isFinite(n) ? n : fallback;
  }

  function luminance(hex) {
    var match = /^#([0-9a-f]{6})$/i.exec(String(hex || ''));
    if (!match) return 0;
    var channels = [0, 2, 4].map(function (offset) {
      var c = parseInt(match[1].slice(offset, offset + 2), 16) / 255;
      return c <= 0.03928 ? c / 12.92 : Math.pow((c + 0.055) / 1.055, 2.4);
    });
    return 0.2126 * channels[0] + 0.7152 * channels[1] + 0.0722 * channels[2];
  }

  /** Führt Block- und Himmel-Palette mit den Standardwerten zusammen. */
  function resolveStackPalette(blocks, sky) {
    var out = {
      block_hue_shift: STACK_DEFAULT.block_hue_shift,
      block_saturation: STACK_DEFAULT.block_saturation,
      sky_inner: STACK_DEFAULT.sky_inner,
      sky_mid: STACK_DEFAULT.sky_mid,
      sky_outer: STACK_DEFAULT.sky_outer
    };
    if (blocks) {
      if (blocks.block_hue_shift !== undefined) {
        out.block_hue_shift = numberOr(blocks.block_hue_shift, STACK_DEFAULT.block_hue_shift);
      }
      if (blocks.block_saturation !== undefined) {
        out.block_saturation = Math.max(0.1, numberOr(blocks.block_saturation, STACK_DEFAULT.block_saturation));
      }
    }
    if (sky) {
      ['sky_inner', 'sky_mid', 'sky_outer'].forEach(function (key) {
        if (typeof sky[key] === 'string' && HEX.test(sky[key])) out[key] = sky[key];
      });
    }
    return out;
  }

  /** Palette eines Canvas-Spiels: Standardwerte plus gültige Auswahlwerte. */
  function resolvePalette(game, palette) {
    if (game === 'stack') {
      var mergedStack = Object.assign({}, palette || {});
      return resolveStackPalette(mergedStack, mergedStack);
    }
    var defaults = CANVAS_DEFAULTS[game] || {};
    var out = Object.assign({}, defaults);
    if (palette) {
      Object.keys(defaults).forEach(function (key) {
        var value = palette[key];
        if (typeof value === 'string' && (HEX.test(value) || RGBA.test(value))) out[key] = value;
      });
    }
    return out;
  }

  /** Grundfarbton eines Blocks wie hueFor(level) in games/stack/game.js. */
  function stackHueFor(level, seed) {
    return 232 + ((level * 13 + ((seed || 0) % 29)) % 46);
  }

  /** Drei Flächenfarben eines Blocks (links, rechts, oben) wie drawBlock. */
  function stackBlockFaces(palette, baseHue) {
    var hue = ((baseHue + palette.block_hue_shift) % 360 + 360) % 360;
    var saturation = palette.block_saturation;
    return [
      'hsl(' + hue + ' ' + Math.round(48 * saturation) + '% 32%)',
      'hsl(' + hue + ' ' + Math.round(52 * saturation) + '% 43%)',
      'hsl(' + hue + ' ' + Math.round(62 * saturation) + '% 64%)'
    ];
  }

  /** Kamera für die feste Bühne 360×640 (Formeln aus camera() in game.js). */
  function stackCamera(level) {
    var towerW = SCENE_WIDEST * 2 * COS30;
    var fitWidth = (VW * 0.76) / towerW;
    var s = clamp(fitWidth, 0.04, BASE_SCALE);
    var headY = Math.min(280, VH * 0.45);
    var groundBaseY = VH - 56 - 500 * s;
    var followBaseY = headY + (level + 1) * SCENE_BLOCK_H * s;
    return { s: s, baseY: Math.max(groundBaseY, followBaseY), centerX: VW / 2 };
  }

  function project(cam, x, y, z) {
    return [
      cam.centerX + (x - z) * COS30 * cam.s,
      cam.baseY + (x + z) * SIN30 * cam.s - y * cam.s
    ];
  }

  function path(ctx, points) {
    ctx.beginPath();
    ctx.moveTo(points[0][0], points[0][1]);
    for (var i = 1; i < points.length; i++) ctx.lineTo(points[i][0], points[i][1]);
    ctx.closePath();
  }

  function quad(ctx, points, fill) {
    path(ctx, points);
    ctx.fillStyle = fill;
    ctx.fill();
  }

  function drawStackBlock(ctx, cam, palette, hue, level) {
    var y0 = level * SCENE_BLOCK_H;
    var y1 = y0 + SCENE_BLOCK_H;
    var x0 = -500;
    var x1 = 500;
    var z0 = -500;
    var z1 = 500;
    var faces = stackBlockFaces(palette, hue);
    // Linke Seite (z = z1)
    quad(ctx, [
      project(cam, x0, y0, z1), project(cam, x1, y0, z1),
      project(cam, x1, y1, z1), project(cam, x0, y1, z1)
    ], faces[0]);
    // Rechte Seite (x = x1)
    quad(ctx, [
      project(cam, x1, y0, z0), project(cam, x1, y0, z1),
      project(cam, x1, y1, z1), project(cam, x1, y1, z0)
    ], faces[1]);
    // Deckfläche
    quad(ctx, [
      project(cam, x0, y1, z0), project(cam, x1, y1, z0),
      project(cam, x1, y1, z1), project(cam, x0, y1, z1)
    ], faces[2]);
  }

  /**
   * Zeichnet die Anprobe in den Canvas. palette darf bereits aufgelöst sein
   * oder nur die Schlüssel eines Looks tragen; Breite/Höhe kommen aus dem
   * Canvas, gezeichnet wird in virtuellen 360×640-Koordinaten.
   */
  function renderStack(ctx, canvas, palette) {
    var w = canvas.width || VW;
    var h = canvas.height || VH;
    var k = Math.min(w / VW, h / VH) || 1;
    var ox = (w - VW * k) / 2;
    var oy = (h - VH * k) / 2;
    var p = resolveStackPalette(palette || {}, palette || {});
    var radius = VH * 0.85;

    ctx.setTransform(1, 0, 0, 1, 0, 0);
    ctx.clearRect(0, 0, w, h);
    // Außenfarbe füllt auch Ränder, falls das Canvas nicht 9:16 ist.
    ctx.fillStyle = p.sky_outer;
    ctx.fillRect(0, 0, w, h);
    ctx.setTransform(k, 0, 0, k, ox, oy);

    var gradient = ctx.createRadialGradient(VW / 2, VH * 0.40, 10, VW / 2, VH * 0.40, radius);
    gradient.addColorStop(0, p.sky_inner);
    gradient.addColorStop(0.45, p.sky_mid);
    gradient.addColorStop(1, p.sky_outer);
    ctx.fillStyle = gradient;
    ctx.fillRect(0, 0, VW, VH);

    // Strahlenkranz wie im Spiel; fester Winkel statt Zeitgeber.
    ctx.save();
    ctx.translate(VW / 2, VH * 0.40);
    ctx.rotate(0.45);
    ctx.fillStyle = 'rgba(255, 255, 255, .05)';
    for (var i = 0; i < 24; i++) {
      var a = (i / 24) * Math.PI * 2;
      ctx.beginPath();
      ctx.moveTo(0, 0);
      ctx.arc(0, 0, radius * 1.8, a, a + (Math.PI * 2 / 24) * 0.55);
      ctx.closePath();
      ctx.fill();
    }
    ctx.restore();

    var cam = stackCamera(SCENE_LEVEL);
    // Schatten unter dem Grundblock
    ctx.globalAlpha = 0.26;
    quad(ctx, [
      project(cam, -500, 0, -500), project(cam, 500, 0, -500),
      project(cam, 500, 0, 500), project(cam, -500, 0, 500)
    ], '#04122b');
    ctx.globalAlpha = 1;

    for (var level = 0; level < SCENE_LEVEL; level++) {
      drawStackBlock(ctx, cam, p, stackHueFor(level, SCENE_SEED), level);
    }
    // Schwebender Block über dem Turm
    drawStackBlock(ctx, cam, p, stackHueFor(SCENE_LEVEL, SCENE_SEED), SCENE_LEVEL);

    // Kopfzeile wie im Spiel: dunkler Verlauf, weiße Schrift mit Schatten.
    var shade = ctx.createLinearGradient(0, 0, 0, 124);
    shade.addColorStop(0, 'rgba(3, 10, 30, .62)');
    shade.addColorStop(1, 'rgba(3, 10, 30, 0)');
    ctx.fillStyle = shade;
    ctx.fillRect(0, 0, VW, 124);
    ctx.save();
    ctx.textAlign = 'center';
    ctx.shadowColor = 'rgba(3, 10, 30, .75)';
    ctx.shadowBlur = 4;
    ctx.shadowOffsetY = 1;
    ctx.fillStyle = 'rgba(255, 255, 255, .94)';
    ctx.font = '600 15px Inter, system-ui, sans-serif';
    ctx.fillText('Dein Turm', VW / 2, 44);
    ctx.fillStyle = '#ffffff';
    ctx.font = '800 42px Manrope, Inter, sans-serif';
    ctx.fillText(String(Math.max(0, SCENE_LEVEL - 1)), VW / 2, 88);
    ctx.restore();
    return p;
  }

  /** Canvas vorbereiten: leeren, Außenfarbe füllen, auf virtuelle Größe skalieren. */
  function beginScene(ctx, canvas, viewW, viewH, outer) {
    var w = canvas.width || viewW;
    var h = canvas.height || viewH;
    var k = Math.min(w / viewW, h / viewH) || 1;
    var ox = (w - viewW * k) / 2;
    var oy = (h - viewH * k) / 2;
    ctx.setTransform(1, 0, 0, 1, 0, 0);
    ctx.clearRect(0, 0, w, h);
    if (outer) {
      ctx.fillStyle = outer;
      ctx.fillRect(0, 0, w, h);
    }
    ctx.setTransform(k, 0, 0, k, ox, oy);
    return { k: k, ox: ox, oy: oy, w: viewW, h: viewH };
  }

  function roundRectPath(ctx, x, y, w, h, r) {
    var radius = Math.min(r, w / 2, h / 2);
    ctx.beginPath();
    ctx.moveTo(x + radius, y);
    ctx.lineTo(x + w - radius, y);
    ctx.quadraticCurveTo(x + w, y, x + w, y + radius);
    ctx.lineTo(x + w, y + h - radius);
    ctx.quadraticCurveTo(x + w, y + h, x + w - radius, y + h);
    ctx.lineTo(x + radius, y + h);
    ctx.quadraticCurveTo(x, y + h, x, y + h - radius);
    ctx.lineTo(x, y + radius);
    ctx.quadraticCurveTo(x, y, x + radius, y);
    ctx.closePath();
  }

  /**
   * Flattervogel: Himmelverlauf, Röhren, Boden, Vogel und Punktestand mit
   * denselben Formeln wie draw() in games/flappy/game.js (virtuell 360×640).
   */
  function renderFlappy(ctx, canvas, palette) {
    var p = resolvePalette('flappy', palette);
    var floorY = 560;
    beginScene(ctx, canvas, VW, VH, p.sky_bottom);

    var sky = ctx.createLinearGradient(0, 0, 0, VH);
    sky.addColorStop(0, p.sky_top);
    sky.addColorStop(0.55, p.sky_mid);
    sky.addColorStop(1, p.sky_bottom);
    ctx.fillStyle = sky;
    ctx.fillRect(0, 0, VW, VH);

    function pipe(x, gapY, gapH) {
      ctx.fillStyle = p.pipe_body;
      ctx.fillRect(x, 0, 60, gapY);
      ctx.fillRect(x, gapY + gapH, 60, floorY - (gapY + gapH));
      ctx.fillStyle = p.pipe_cap;
      ctx.fillRect(x - 3, Math.max(0, gapY - 18), 66, 18);
      ctx.fillRect(x - 3, gapY + gapH, 66, 18);
    }
    pipe(248, 236, 150);

    ctx.fillStyle = p.ground;
    ctx.fillRect(0, floorY, VW, VH - floorY);
    ctx.fillStyle = p.ground_edge;
    ctx.fillRect(0, floorY, VW, 6);

    // Vogel
    ctx.save();
    ctx.translate(112, 311);
    ctx.rotate(0.12);
    ctx.fillStyle = p.bird_body;
    ctx.beginPath();
    ctx.arc(0, 0, 14, 0, Math.PI * 2);
    ctx.fill();
    ctx.fillStyle = p.bird_belly;
    ctx.beginPath();
    if (typeof ctx.ellipse === 'function') ctx.ellipse(0, 4, 8.5, 5.5, -0.4, 0, Math.PI * 2);
    else ctx.arc(0, 4, 6, 0, Math.PI * 2);
    ctx.fill();
    ctx.fillStyle = p.bird_eye;
    ctx.beginPath();
    ctx.arc(5, -4, 2.4, 0, Math.PI * 2);
    ctx.fill();
    ctx.fillStyle = p.bird_beak;
    ctx.beginPath();
    ctx.moveTo(13, 0);
    ctx.lineTo(20, 2.5);
    ctx.lineTo(13, 5);
    ctx.closePath();
    ctx.fill();
    ctx.restore();

    // Punktestand: helle Himmel bekommen dunkle Schrift mit heller Kontur.
    ctx.save();
    ctx.font = '800 30px Manrope, Inter, sans-serif';
    ctx.textAlign = 'center';
    if (luminance(p.sky_top) > 0.4) {
      ctx.lineJoin = 'round';
      ctx.lineWidth = 6;
      ctx.strokeStyle = 'rgba(255, 255, 255, .9)';
      ctx.strokeText('12', VW / 2, 56);
      ctx.fillStyle = p.ground;
      ctx.fillText('12', VW / 2, 56);
    } else {
      ctx.fillStyle = 'rgba(255, 255, 255, .92)';
      ctx.fillText('12', VW / 2, 56);
    }
    ctx.restore();
    return p;
  }

  /**
   * Schlange: Feld mit Schachbrett, Gitter, Wand, Körperverlauf, Kopf und
   * Futter nach den Formeln aus games/snake/game.js (virtuell 360×640).
   */
  function renderSnake(ctx, canvas, palette) {
    var p = resolvePalette('snake', palette);
    beginScene(ctx, canvas, VW, VH, p.board_sky_top);

    var sky = ctx.createLinearGradient(0, 0, 0, VH);
    sky.addColorStop(0, p.board_sky_top);
    sky.addColorStop(0.55, p.board_sky_mid);
    sky.addColorStop(1, p.board_sky_bottom);
    ctx.fillStyle = sky;
    ctx.fillRect(0, 0, VW, VH);

    var cell = 32;
    var ox = 20;
    var oy = 180;
    var boardSize = cell * 10;

    ctx.fillStyle = p.board_bg;
    roundRectPath(ctx, ox - 2, oy - 2, boardSize + 4, boardSize + 4, 10);
    ctx.fill();
    for (var cy = 0; cy < 10; cy++) {
      for (var cx = 0; cx < 10; cx++) {
        if ((cx + cy) % 2 !== 0) continue;
        ctx.fillStyle = p.board_check;
        ctx.fillRect(ox + cx * cell, oy + cy * cell, cell, cell);
      }
    }
    ctx.strokeStyle = p.board_line;
    ctx.lineWidth = 1;
    for (var gx = 1; gx < 10; gx++) {
      ctx.beginPath();
      ctx.moveTo(ox + gx * cell, oy);
      ctx.lineTo(ox + gx * cell, oy + boardSize);
      ctx.stroke();
    }
    for (var gy = 1; gy < 10; gy++) {
      ctx.beginPath();
      ctx.moveTo(ox, oy + gy * cell);
      ctx.lineTo(ox + boardSize, oy + gy * cell);
      ctx.stroke();
    }
    ctx.strokeStyle = p.board_wall;
    ctx.lineWidth = 2;
    ctx.strokeRect(ox + 1, oy + 1, boardSize - 2, boardSize - 2);

    function center(cx, cy) {
      return [ox + (cx + 0.5) * cell, oy + (cy + 0.5) * cell];
    }
    var cells = [[1, 6], [2, 6], [3, 6], [4, 6], [4, 5], [4, 4], [4, 3]];
    function traceBody() {
      ctx.beginPath();
      for (var i = 0; i < cells.length; i++) {
        var pt = center(cells[i][0], cells[i][1]);
        if (i === 0) ctx.moveTo(pt[0], pt[1]);
        else ctx.lineTo(pt[0], pt[1]);
      }
    }
    ctx.lineCap = 'round';
    ctx.lineJoin = 'round';
    traceBody();
    ctx.strokeStyle = p.snake_outline;
    ctx.lineWidth = cell * 0.84;
    ctx.stroke();

    var bodyGradient = ctx.createLinearGradient(0, oy, 0, oy + boardSize);
    bodyGradient.addColorStop(0, p.snake_light);
    bodyGradient.addColorStop(0.45, p.snake_mid);
    bodyGradient.addColorStop(1, p.snake_dark);
    traceBody();
    ctx.strokeStyle = bodyGradient;
    ctx.lineWidth = cell * 0.66;
    ctx.stroke();

    // Kopf
    var head = center(4, 3);
    ctx.fillStyle = p.snake_head;
    ctx.strokeStyle = p.snake_outline;
    ctx.lineWidth = Math.max(1.4, cell * 0.09);
    ctx.beginPath();
    ctx.arc(head[0], head[1], cell * 0.46, 0, Math.PI * 2);
    ctx.fill();
    ctx.stroke();

    // Futter (Beere): Körper, Glanzlicht, Stiel, Blatt
    var food = center(7, 3);
    ctx.fillStyle = p.food_dark;
    ctx.beginPath();
    ctx.arc(food[0], food[1] + 2, cell * 0.34, 0, Math.PI * 2);
    ctx.fill();
    ctx.fillStyle = p.food_body;
    ctx.beginPath();
    ctx.arc(food[0], food[1], cell * 0.3, 0, Math.PI * 2);
    ctx.fill();
    ctx.fillStyle = p.food_light;
    ctx.beginPath();
    ctx.arc(food[0] - 3.5, food[1] - 4, cell * 0.11, 0, Math.PI * 2);
    ctx.fill();
    ctx.strokeStyle = p.food_stem;
    ctx.lineWidth = 3;
    ctx.beginPath();
    ctx.moveTo(food[0], food[1] - cell * 0.28);
    ctx.lineTo(food[0] + 3, food[1] - cell * 0.62);
    ctx.stroke();
    ctx.fillStyle = p.food_leaf;
    ctx.beginPath();
    ctx.arc(food[0] + 8, food[1] - cell * 0.58, 5, 0, Math.PI * 2);
    ctx.fill();

    // Kopfzeile mit Punktestand
    ctx.fillStyle = '#f2f3f5';
    ctx.font = '800 30px Manrope, Inter, sans-serif';
    ctx.textAlign = 'center';
    ctx.fillText('12', VW / 2, 112);
    return p;
  }

  /** Pong: Spielfeld, Linie, Kreis, Schläger und Ball wie draw() in games/pong/game.js. */
  function renderPong(ctx, canvas, palette) {
    var p = resolvePalette('pong', palette);
    var W = 480;
    var H = 360;
    beginScene(ctx, canvas, W, H, p.board_bg);

    ctx.fillStyle = p.board_bg;
    ctx.fillRect(0, 0, W, H);
    ctx.strokeStyle = p.board_edge;
    ctx.lineWidth = 2;
    ctx.strokeRect(1, 1, W - 2, H - 2);

    ctx.save();
    ctx.strokeStyle = p.board_line;
    ctx.lineWidth = 2;
    if (typeof ctx.setLineDash === 'function') ctx.setLineDash([10, 10]);
    ctx.beginPath();
    ctx.moveTo(W / 2, 14);
    ctx.lineTo(W / 2, H - 14);
    ctx.stroke();
    ctx.restore();

    ctx.save();
    ctx.strokeStyle = p.board_line;
    ctx.lineWidth = 2;
    ctx.beginPath();
    ctx.arc(W / 2, H / 2, 58, 0, Math.PI * 2);
    ctx.stroke();
    ctx.restore();

    function paddle(x, y, color) {
      roundRectPath(ctx, x, y, 12, 76, 4);
      ctx.fillStyle = color;
      ctx.fill();
      ctx.lineWidth = 1.5;
      ctx.strokeStyle = p.paddle_edge;
      ctx.stroke();
    }
    paddle(30, 104, p.paddle_left);
    paddle(438, 186, p.paddle_right);

    ctx.beginPath();
    ctx.arc(252, 150, 9, 0, Math.PI * 2);
    ctx.fillStyle = p.ball;
    ctx.fill();
    ctx.lineWidth = 1.5;
    ctx.strokeStyle = p.ball_edge;
    ctx.stroke();
    return p;
  }

  var RENDERERS = {
    stack: renderStack,
    flappy: renderFlappy,
    snake: renderSnake,
    pong: renderPong
  };

  /** Steht die Kombination in der Warnmatrix des Servers? (Altformat) */
  function combinationWarned(config, blocksKey, skyKey) {
    var list = (config && config.warnings) || [];
    for (var i = 0; i < list.length; i++) {
      if (list[i][0] === blocksKey && list[i][1] === skyKey) return true;
    }
    return false;
  }

  function has(object, key) {
    return Object.prototype.hasOwnProperty.call(object, key);
  }

  function formatValue(value, unit) {
    if (value === null || value === undefined) return '–';
    var number = Number(value).toFixed(1).replace('.', ',');
    return unit === 'delta' ? 'ΔE ' + number : number + ':1';
  }

  function mergeCss(config, selection) {
    var css = {};
    var tone = '';
    var order = Object.prototype.toString.call(config.order) === '[object Array]' ? config.order : null;
    function take(slot, key) {
      var sets = config[slot] || {};
      var item = sets[key] || {};
      if (item.css && typeof item.css === 'object') {
        Object.keys(item.css).forEach(function (name) { css[name] = item.css[name]; });
      }
      if (item.tone === 'light' || item.tone === 'dark') tone = item.tone;
    }
    if (order) {
      order.forEach(function (pair) {
        if (selection[pair[0]] === pair[1]) take(pair[0], pair[1]);
      });
    } else {
      (config.slots || []).forEach(function (slot) { take(slot, selection[slot]); });
    }
    return { css: css, tone: tone };
  }

  function mergePalette(config, selection) {
    var palette = {};
    var order = Object.prototype.toString.call(config.order) === '[object Array]' ? config.order : null;
    function take(slot, key) {
      var sets = config[slot] || {};
      var item = sets[key] || {};
      if (item.palette && typeof item.palette === 'object') {
        Object.keys(item.palette).forEach(function (name) { palette[name] = item.palette[name]; });
      }
    }
    if (order) {
      order.forEach(function (pair) {
        if (selection[pair[0]] === pair[1]) take(pair[0], pair[1]);
      });
    } else {
      (config.slots || []).forEach(function (slot) { take(slot, selection[slot]); });
    }
    return palette;
  }

  /** Zustand aus Ergebnismatrix oder Altformat (nur warnings) bestimmen. */
  function evaluate(config, selection, slots) {
    var checks = config.checks || null;
    var results = config.results || null;
    if (checks && results) {
      var key = slots.map(function (slot) { return selection[slot]; }).join('|');
      var values = results[key] || [];
      var failed = [];
      var list = [];
      var okCount = 0;
      checks.forEach(function (check, i) {
        var value = has(values, i) && values[i] !== null && values[i] !== undefined ? Number(values[i]) : null;
        var ok = value === null || value >= Number(check.min);
        if (ok) okCount++;
        else failed.push(String(check.label));
        list.push({ ok: ok, value: value, unit: String(check.unit || 'ratio') });
      });
      return { warn: failed.length > 0, failed: failed, list: list, okCount: okCount };
    }
    // Altformat der Stack-Selbsttests: nur eine Warnliste mit zwei Schlüsseln.
    var warned = combinationWarned(config, selection[slots[0]], selection[slots[1]]);
    return { warn: warned, failed: [], list: null, okCount: 0 };
  }

  function initPreview(rootEl) {
    if (rootEl.getAttribute('data-look-preview-ready') === '1') return null;
    var config = null;
    try {
      config = JSON.parse(rootEl.getAttribute('data-look-preview') || '');
    } catch (e) {
      return null;
    }
    if (!config || typeof config.game !== 'string') return null;
    var game = config.game;
    var slots = (Object.prototype.toString.call(config.slots) === '[object Array]' && config.slots.length)
      ? config.slots.slice()
      : (game === 'stack' ? ['blocks', 'sky'] : []);
    if (!slots.length) return null;
    var selects = {};
    var selection = {};
    for (var s = 0; s < slots.length; s++) {
      var slot = slots[s];
      var select = rootEl.querySelector('[data-try-slot-select="' + slot + '"]')
        || rootEl.querySelector('[data-try-' + slot + ']');
      if (!select) return null;
      selects[slot] = select;
      selection[slot] = select.value;
    }
    var status = rootEl.querySelector('[data-try-status]');
    if (!status) return null;
    var visual = rootEl.querySelector('canvas.look-try-canvas') || rootEl.querySelector('canvas') || rootEl.querySelector('[data-try-scene]');
    var isCanvas = config.kind !== 'dom' && !!RENDERERS[game];
    var ctx = null;
    if (isCanvas) {
      if (!visual || !visual.getContext) return null;
      ctx = visual.getContext('2d');
      if (!ctx) return null;
    }
    rootEl.setAttribute('data-look-preview-ready', '1');

    var texts = config.texts || {};
    var badge = status.querySelector('[data-try-badge]');
    var text = status.querySelector('[data-try-text]');
    var checksRoot = rootEl.querySelector('[data-try-checks]');
    var checkItems = [];
    if (checksRoot && typeof checksRoot.querySelectorAll === 'function') {
      checkItems = Array.prototype.slice.call(checksRoot.querySelectorAll('[data-try-check-list] li'));
    }
    var checksSummary = rootEl.querySelector('[data-try-checks-summary]');
    var appliedCss = [];

    function readSelection() {
      var current = {};
      for (var i = 0; i < slots.length; i++) current[slots[i]] = selects[slots[i]].value;
      return current;
    }

    function applyDom(scene, css, tone) {
      if (!scene || !scene.style) return;
      appliedCss.forEach(function (name) {
        if (typeof scene.style.removeProperty === 'function') scene.style.removeProperty('--look-' + name);
      });
      appliedCss = [];
      Object.keys(css).forEach(function (name) {
        if (typeof scene.style.setProperty === 'function') {
          scene.style.setProperty('--look-' + name, String(css[name]));
          appliedCss.push(name);
        }
      });
      if (tone) scene.setAttribute('data-look-tone', tone);
      else if (scene.removeAttribute) scene.removeAttribute('data-look-tone');
    }

    function draw() {
      var current = readSelection();
      selection = current;
      var names = [];
      for (var i = 0; i < slots.length; i++) {
        var slot = slots[i];
        var sets = config[slot] || {};
        var item = sets[current[slot]] || sets[''] || {};
        names.push(item.name || current[slot] || 'Standard');
      }
      if (isCanvas) {
        RENDERERS[game](ctx, visual, mergePalette(config, current));
      } else {
        var merged = mergeCss(config, current);
        applyDom(visual, merged.css, merged.tone);
      }
      var ariaLabel = 'Anprobe: ' + names.join(' mit ');
      if (visual && visual.setAttribute) visual.setAttribute('aria-label', ariaLabel);

      var state = evaluate(config, current, slots);
      var warned = state.warn;
      status.classList.toggle('is-warn', warned);
      status.classList.toggle('is-ok', !warned);
      status.setAttribute('data-warn', warned ? '1' : '0');
      if (visual && visual.setAttribute) visual.setAttribute('data-warn', warned ? '1' : '0');
      if (badge) badge.textContent = warned ? (texts.warn_badge || 'Kontrast gering') : (texts.ok_badge || 'Gut lesbar');
      if (text) {
        var message = warned ? (texts.warn_text || '') : (texts.ok_text || '');
        if (warned) message = message.replace('{parts}', state.failed.join(', '));
        text.textContent = message;
      }
      if (state.list && checkItems.length) {
        state.list.forEach(function (entry, index) {
          var li = checkItems[index];
          if (!li) return;
          li.setAttribute('data-ok', entry.ok ? '1' : '0');
          var valueEl = typeof li.querySelector === 'function' ? li.querySelector('[data-try-check-value]') : null;
          if (valueEl) valueEl.textContent = formatValue(entry.value, entry.unit);
        });
        if (checksSummary) checksSummary.textContent = state.okCount + ' von ' + state.list.length + ' Regeln erfüllt';
      }
    }

    function syncUrl() {
      try {
        var url = new URL(window.location.href);
        for (var i = 0; i < slots.length; i++) {
          url.searchParams.set('try_' + slots[i], selects[slots[i]].value);
        }
        history.replaceState(null, '', url.pathname + url.search + url.hash);
      } catch (e) { /* Adresse ist nur Komfort */ }
    }

    function apply(nextSelection, options) {
      // Erst prüfen, ob alle Schlüssel zur Konfiguration passen.
      for (var i = 0; i < slots.length; i++) {
        var slot = slots[i];
        var key = nextSelection[slot];
        if (typeof key !== 'string' || !has(config[slot] || {}, key)) return false;
      }
      for (var j = 0; j < slots.length; j++) selects[slots[j]].value = nextSelection[slots[j]];
      draw();
      syncUrl();
      if (options && options.scroll) {
        if (typeof rootEl.scrollIntoView === 'function') {
          var reduce = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
          rootEl.scrollIntoView({ behavior: reduce ? 'auto' : 'smooth', block: 'start' });
        }
        // Der Fokus folgt dem Klick in die Anprobe, damit die Tastatur dort weitergeht.
        var heading = rootEl.querySelector('h2, h3');
        if (heading && typeof heading.focus === 'function') {
          try { heading.focus({ preventScroll: true }); } catch (e) { heading.focus(); }
        }
      }
      return true;
    }

    for (var k = 0; k < slots.length; k++) {
      (function (slot) {
        selects[slot].addEventListener('change', function () { draw(); syncUrl(); });
      })(slots[k]);
    }

    // Sofort zeichnen; laden Schriften später fertig, zeichnet boot() nach.
    draw();

    return {
      root: rootEl,
      game: game,
      slots: slots,
      selects: selects,
      canvas: isCanvas ? visual : null,
      scene: isCanvas ? null : visual,
      status: status,
      draw: draw,
      apply: apply,
      selection: function () { return readSelection(); },
      hasSlotKey: function (slot, key) { return has(config[slot] || {}, key); }
    };
  }

  var linksBound = false;
  var activeInstances = [];

  function bindTryLinks() {
    if (linksBound || typeof document === 'undefined') return;
    linksBound = true;
    // „Anprobe“ auf Karten und Sets wechselt die Vorschau ohne Neuladen.
    // Ohne Skript oder bei fremdem Schlüssel bleibt der normale Link gültig.
    document.addEventListener('click', function (event) {
      if (event.defaultPrevented || event.button !== 0
        || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
      var link = event.target && event.target.closest ? event.target.closest('a[data-try-slot]') : null;
      if (!link || !activeInstances.length) return;
      var instance = activeInstances[0];
      var slot = link.getAttribute('data-try-slot');
      var next = instance.selection();
      if (slot === 'set') {
        var rawSet = link.getAttribute('data-try-set');
        var setSlots = null;
        if (rawSet) {
          try { setSlots = JSON.parse(rawSet); } catch (e) { setSlots = null; }
        }
        if (!setSlots || typeof setSlots !== 'object') {
          // Altformat: data-try-<slot> an jedem Slot des Sets.
          setSlots = {};
          for (var i = 0; i < instance.slots.length; i++) {
            var value = link.getAttribute('data-try-' + instance.slots[i]);
            if (value !== null) setSlots[instance.slots[i]] = value;
          }
        }
        var count = 0;
        for (var s = 0; s < instance.slots.length; s++) {
          var setName = instance.slots[s];
          if (has(setSlots, setName)) {
            if (!instance.hasSlotKey(setName, String(setSlots[setName]))) return;
            next[setName] = String(setSlots[setName]);
            count++;
          }
        }
        if (count === 0) return;
      } else if (slot) {
        var itemKey = link.getAttribute('data-try-item') || '';
        if (!instance.hasSlotKey(slot, itemKey)) return;
        next[slot] = itemKey;
      } else {
        return;
      }
      event.preventDefault();
      instance.apply(next, { scroll: true });
    });
  }

  /** Alle Anproben der Seite starten; gibt die aktiven Instanzen zurück. */
  function initAll(doc) {
    var d = doc || (typeof document !== 'undefined' ? document : null);
    if (!d) return [];
    var ready = [];
    var roots = d.querySelectorAll('[data-look-preview]');
    Array.prototype.forEach.call(roots, function (rootEl) {
      try {
        var instance = initPreview(rootEl);
        if (instance) ready.push(instance);
      } catch (e) { /* Ohne Skript bleibt die serverseitige Auswahl gültig. */ }
    });
    activeInstances = ready;
    if (ready.length) bindTryLinks();
    return ready;
  }

  if (typeof document !== 'undefined') {
    var boot = function () {
      var ready = initAll(document);
      // Schriften können nach dem ersten Zeichnen fertig geladen sein.
      if (ready.length && document.fonts && document.fonts.ready && document.fonts.ready.then) {
        document.fonts.ready.then(function () {
          ready.forEach(function (item) { item.draw(); });
        });
      }
    };
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', boot);
    else boot();
  }

  root.LookPreview = {
    VW: VW,
    VH: VH,
    STACK_DEFAULT: STACK_DEFAULT,
    FLAPPY_DEFAULT: FLAPPY_DEFAULT,
    SNAKE_DEFAULT: SNAKE_DEFAULT,
    PONG_DEFAULT: PONG_DEFAULT,
    resolveStackPalette: resolveStackPalette,
    resolvePalette: resolvePalette,
    stackHueFor: stackHueFor,
    stackBlockFaces: stackBlockFaces,
    stackCamera: stackCamera,
    combinationWarned: combinationWarned,
    formatValue: formatValue,
    renderStack: renderStack,
    renderFlappy: renderFlappy,
    renderSnake: renderSnake,
    renderPong: renderPong,
    initAll: initAll
  };
})(typeof window !== 'undefined' ? window : globalThis);
