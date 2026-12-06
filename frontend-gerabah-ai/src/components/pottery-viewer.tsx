"use client";

import { ContactShadows, OrbitControls } from "@react-three/drei";
import { Canvas } from "@react-three/fiber";
import { useEffect, useMemo, useRef } from "react";
import * as THREE from "three";

type PotteryShape = "vase" | "kendi" | "bowl" | "plate";
type ProfilePoint = { height_ratio: number; radius_ratio: number };
type DecorationBand = {
  height_ratio: number;
  width_ratio: number;
  pattern: "diamonds" | "triangles" | "chevrons" | "waves" | "dots" | "stripes";
  color_hex: string;
  accent_color_hex: string;
};
type PotteryParameters = {
  shape_type?: string;
  height_cm?: number;
  diameter_cm?: number;
  neck_ratio?: number;
  belly_ratio?: number;
  base_ratio?: number;
  shoulder_ratio?: number;
  rim_flare_ratio?: number;
  color_hex?: string;
  finish?: string;
  motif?: string;
  surface_texture?: string;
  rim_style?: string;
  foot_style?: string;
  handle_count?: number;
  handle_top_ratio?: number;
  handle_bottom_ratio?: number;
  handle_protrusion_ratio?: number;
  handle_thickness_ratio?: number;
  has_lid?: boolean;
  lid_style?: string;
  lid_height_ratio?: number;
  lid_knob_ratio?: number;
  foot_height_ratio?: number;
  spout_ratio?: number;
  detail_level?: number;
  profile_points?: ProfilePoint[];
  motif_density?: number;
  motif_placement?: "full" | "upper";
  decoration_bands?: DecorationBand[];
};
type PotteryViewerProps = { shape?: PotteryShape; color?: string; className?: string; background?: string; parameters?: PotteryParameters };
type SurfaceTextures = { colorMap: THREE.CanvasTexture; bumpMap: THREE.CanvasTexture };
type DecorativeMotif = "floral_carving" | "leaf_carving" | "batik_kawung" | "batik_parang" | "batik_megamendung";
const EMPTY_DECORATION_BANDS: DecorationBand[] = [];

const profiles: Record<PotteryShape, [number, number][]> = {
  vase: [[0, 0], [0.23, 0.02], [0.37, 0.1], [0.48, 0.32], [0.52, 0.62], [0.44, 0.88], [0.29, 1.08], [0.24, 1.36], [0.27, 1.53], [0.22, 1.55]],
  kendi: [[0, 0], [0.24, 0.03], [0.43, 0.14], [0.57, 0.38], [0.58, 0.68], [0.46, 0.92], [0.28, 1.05], [0.18, 1.02], [0.15, 1.2], [0.18, 1.26]],
  bowl: [[0, 0.06], [0.29, 0.04], [0.56, 0.1], [0.77, 0.25], [0.88, 0.5], [0.9, 0.72], [0.83, 0.76]],
  plate: [[0, 0], [0.34, 0.02], [0.62, 0.05], [0.82, 0.12], [0.94, 0.3], [0.98, 0.56], [1, 0.82], [1, 1]],
};

function clamp(value: number, minimum: number, maximum: number) {
  return Math.min(maximum, Math.max(minimum, value));
}

function getRadiusAtHeight(profile: ProfilePoint[], heightRatio: number) {
  const points = [...profile].sort((left, right) => left.height_ratio - right.height_ratio);
  if (heightRatio <= points[0].height_ratio) return points[0].radius_ratio;

  for (let index = 0; index < points.length - 1; index++) {
    const lower = points[index];
    const upper = points[index + 1];
    if (heightRatio <= upper.height_ratio) {
      const span = upper.height_ratio - lower.height_ratio || 0.0001;
      const progress = (heightRatio - lower.height_ratio) / span;
      return lower.radius_ratio + progress * (upper.radius_ratio - lower.radius_ratio);
    }
  }

  return points[points.length - 1].radius_ratio;
}

function drawDecorativeMotif(
  context: CanvasRenderingContext2D,
  motif: DecorativeMotif,
  x: number,
  y: number,
  width: number,
  height: number,
  isBumpMap: boolean,
) {
  const centerX = x + width / 2;
  const centerY = y + height / 2;
  const petal = (angle: number) => {
    context.save();
    context.rotate(angle);
    context.beginPath();
    context.ellipse(0, -height * 0.18, width * 0.13, height * 0.18, 0, 0, Math.PI * 2);
    context.fill();
    context.stroke();
    context.restore();
  };

  context.save();
  context.translate(centerX, centerY);
  context.strokeStyle = isBumpMap ? "#555555" : "rgba(70, 34, 20, 0.72)";
  context.fillStyle = isBumpMap ? "#a4a4a4" : "rgba(244, 211, 176, 0.36)";
  context.lineWidth = Math.max(1.3, Math.min(width, height) * 0.035);
  context.lineCap = "round";
  context.lineJoin = "round";

  if (motif === "floral_carving") {
    for (let index = 0; index < 8; index++) {
      petal((Math.PI * 2 * index) / 8);
    }
    context.beginPath();
    context.arc(0, 0, Math.min(width, height) * 0.07, 0, Math.PI * 2);
    context.fill();
    context.stroke();
  } else if (motif === "batik_kawung") {
    for (let index = 0; index < 4; index++) {
      petal((Math.PI * 2 * index) / 4);
    }
    context.beginPath();
    context.moveTo(0, -height * 0.09);
    context.lineTo(width * 0.08, 0);
    context.lineTo(0, height * 0.09);
    context.lineTo(-width * 0.08, 0);
    context.closePath();
    context.fill();
    context.stroke();
  } else if (motif === "leaf_carving") {
    context.beginPath();
    context.moveTo(0, height * 0.38);
    context.quadraticCurveTo(width * 0.04, 0, 0, -height * 0.38);
    context.stroke();
    for (let index = 0; index < 3; index++) {
      const leafY = height * (0.22 - index * 0.2);
      for (const direction of [-1, 1]) {
        context.save();
        context.translate(direction * width * 0.06, leafY);
        context.rotate(direction * -0.75);
        context.beginPath();
        context.ellipse(0, 0, width * 0.075, height * 0.14, 0, 0, Math.PI * 2);
        context.fill();
        context.stroke();
        context.restore();
      }
    }
  } else if (motif === "batik_parang") {
    for (let index = -1; index <= 1; index++) {
      const offset = index * height * 0.28;
      context.beginPath();
      context.moveTo(-width * 0.48, height * 0.34 + offset);
      context.bezierCurveTo(-width * 0.14, height * 0.2 + offset, -width * 0.12, -height * 0.16 + offset, width * 0.48, -height * 0.34 + offset);
      context.stroke();
      context.beginPath();
      context.moveTo(-width * 0.4, height * 0.43 + offset);
      context.lineTo(-width * 0.27, height * 0.31 + offset);
      context.lineTo(-width * 0.18, height * 0.4 + offset);
      context.stroke();
    }
  } else {
    for (let index = 0; index < 4; index++) {
      const radiusX = width * (0.22 + index * 0.055);
      const radiusY = height * (0.12 + index * 0.025);
      context.beginPath();
      context.ellipse(0, -height * 0.1, radiusX, radiusY, 0, Math.PI, 0);
      context.stroke();
    }
    context.beginPath();
    context.arc(0, height * 0.02, width * 0.1, Math.PI * 1.05, Math.PI * 1.95);
    context.stroke();
  }

  context.restore();
}

function drawDecorationBand(
  colorContext: CanvasRenderingContext2D,
  bumpContext: CanvasRenderingContext2D,
  band: DecorationBand,
  size: number,
  density: number,
) {
  const bandHeight = size * clamp(band.width_ratio, 0.01, 0.2);
  const centerY = (1 - clamp(band.height_ratio, 0.05, 0.95)) * size;
  const top = clamp(centerY - bandHeight / 2, 0, size - bandHeight);
  const columns = 10 + density * 3;
  const cellWidth = size / columns;
  const centerX = (index: number) => index * cellWidth + cellWidth / 2;
  const centerBandY = top + bandHeight / 2;

  colorContext.fillStyle = band.color_hex;
  colorContext.fillRect(0, top, size, bandHeight);
  bumpContext.fillStyle = "#808080";
  bumpContext.fillRect(0, top, size, bandHeight);

  for (const [context, isBumpMap] of [[colorContext, false], [bumpContext, true]] as const) {
    context.save();
    context.beginPath();
    context.rect(0, top, size, bandHeight);
    context.clip();
    context.strokeStyle = isBumpMap ? "#555555" : band.accent_color_hex;
    context.fillStyle = isBumpMap ? "#a0a0a0" : band.accent_color_hex;
    context.lineWidth = Math.max(1.5, bandHeight * 0.055);
    context.lineJoin = "miter";

    if (band.pattern === "diamonds") {
      for (let index = 0; index < columns; index++) {
        const x = centerX(index);
        context.beginPath();
        context.moveTo(x, top + bandHeight * 0.08);
        context.lineTo(x + cellWidth * 0.42, centerBandY);
        context.lineTo(x, top + bandHeight * 0.92);
        context.lineTo(x - cellWidth * 0.42, centerBandY);
        context.closePath();
        context.fill();
        context.stroke();
        context.beginPath();
        context.arc(x, centerBandY, Math.max(1.5, bandHeight * 0.07), 0, Math.PI * 2);
        context.fillStyle = isBumpMap ? "#5b5b5b" : band.color_hex;
        context.fill();
        context.fillStyle = isBumpMap ? "#a0a0a0" : band.accent_color_hex;
      }
    } else if (band.pattern === "triangles") {
      for (let index = 0; index < columns; index++) {
        const x = index * cellWidth;
        context.beginPath();
        context.moveTo(x, top);
        context.lineTo(x + cellWidth, top);
        context.lineTo(x + cellWidth / 2, top + bandHeight);
        context.closePath();
        context.fill();
        context.stroke();
      }
    } else if (band.pattern === "chevrons") {
      context.beginPath();
      for (let index = 0; index <= columns * 2; index++) {
        const x = (index / (columns * 2)) * size;
        const y = top + (index % 2 === 0 ? bandHeight * 0.12 : bandHeight * 0.88);
        if (index === 0) context.moveTo(x, y);
        else context.lineTo(x, y);
      }
      context.stroke();
    } else if (band.pattern === "waves") {
      context.beginPath();
      for (let x = 0; x <= size; x += 2) {
        const y = centerBandY + Math.sin((x / size) * Math.PI * 2 * columns) * bandHeight * 0.3;
        if (x === 0) context.moveTo(x, y);
        else context.lineTo(x, y);
      }
      context.stroke();
    } else if (band.pattern === "dots") {
      for (let index = 0; index < columns; index++) {
        context.beginPath();
        context.arc(centerX(index), centerBandY, bandHeight * 0.18, 0, Math.PI * 2);
        context.fill();
      }
    } else {
      for (let index = 0; index <= columns; index++) {
        const x = index * cellWidth;
        context.beginPath();
        context.moveTo(x, top);
        context.lineTo(x, top + bandHeight);
        context.stroke();
      }
    }

    context.restore();
  }
}

function createSurfaceTextures(color: string, motif: string, surfaceTexture: string, finish: string, detailLevel: number, motifDensity: number, motifPlacement: "full" | "upper", decorationBands: DecorationBand[]): SurfaceTextures {
  const size = 512;
  const colorCanvas = document.createElement("canvas");
  const bumpCanvas = document.createElement("canvas");
  colorCanvas.width = size;
  colorCanvas.height = size;
  bumpCanvas.width = size;
  bumpCanvas.height = size;

  const colorContext = colorCanvas.getContext("2d");
  const bumpContext = bumpCanvas.getContext("2d");
  if (!colorContext || !bumpContext) throw new Error("Canvas tidak dapat membuat tekstur gerabah.");

  colorContext.fillStyle = color;
  colorContext.fillRect(0, 0, size, size);
  bumpContext.fillStyle = "#808080";
  bumpContext.fillRect(0, 0, size, size);

  const detail = clamp(Math.round(detailLevel), 1, 5);
  const density = clamp(Math.round(motifDensity), 1, 5);
  decorationBands.forEach((band) => drawDecorationBand(colorContext, bumpContext, band, size, density));
  const motifStartY = 0;
  const motifHeight = motifPlacement === "upper" ? size * 0.32 : size;
  const ribCount = 8 + density * 2;
  if ((motif === "vertical_ribs" && decorationBands.length === 0) || surfaceTexture === "ribbed") {
    for (let index = 0; index <= ribCount; index++) {
      const x = (index / ribCount) * size;
      colorContext.strokeStyle = index % 2 === 0 ? "rgba(77, 39, 24, 0.18)" : "rgba(255, 230, 202, 0.16)";
      colorContext.lineWidth = 3;
      colorContext.beginPath();
      colorContext.moveTo(x, surfaceTexture === "ribbed" ? 0 : motifStartY);
      colorContext.lineTo(x, surfaceTexture === "ribbed" ? size : motifStartY + motifHeight);
      colorContext.stroke();
      bumpContext.strokeStyle = index % 2 === 0 ? "#626262" : "#aaaaaa";
      bumpContext.lineWidth = 4;
      bumpContext.beginPath();
      bumpContext.moveTo(x, surfaceTexture === "ribbed" ? 0 : motifStartY);
      bumpContext.lineTo(x, surfaceTexture === "ribbed" ? size : motifStartY + motifHeight);
      bumpContext.stroke();
    }
  }

  if (motif === "horizontal_grooves" && decorationBands.length === 0) {
    const grooveCount = 4 + density * 2;
    for (let index = 1; index <= grooveCount; index++) {
      const y = motifStartY + (index / (grooveCount + 1)) * motifHeight;
      colorContext.strokeStyle = "rgba(74, 37, 23, 0.28)";
      colorContext.lineWidth = 3;
      colorContext.beginPath();
      colorContext.moveTo(0, y);
      colorContext.lineTo(size, y);
      colorContext.stroke();
      bumpContext.strokeStyle = "#555555";
      bumpContext.lineWidth = 4;
      bumpContext.beginPath();
      bumpContext.moveTo(0, y);
      bumpContext.lineTo(size, y);
      bumpContext.stroke();
    }
  }

  if ((motif === "spiral_groove" || motif === "carved_waves") && decorationBands.length === 0) {
    const waveCount = 3 + density;
    for (let index = 1; index <= waveCount; index++) {
      const baseY = motifStartY + (index / (waveCount + 1)) * motifHeight;
      for (const context of [colorContext, bumpContext]) {
        context.beginPath();
        for (let x = 0; x <= size; x += 4) {
          const y = baseY + Math.sin((x / size) * Math.PI * 6) * motifHeight * 0.035;
          if (x === 0) context.moveTo(x, y);
          else context.lineTo(x, y);
        }
        context.strokeStyle = context === colorContext ? "rgba(74, 37, 23, 0.23)" : "#5c5c5c";
        context.lineWidth = context === colorContext ? 2 : 3;
        context.stroke();
      }
    }
  }

  const decorativeMotifs: DecorativeMotif[] = ["floral_carving", "leaf_carving", "batik_kawung", "batik_parang", "batik_megamendung"];
  if (decorativeMotifs.includes(motif as DecorativeMotif) && decorationBands.length === 0) {
    const columns = 2 + density * 2;
    const rows = 2 + density;
    const cellWidth = size / columns;
    const cellHeight = motifHeight / rows;
    for (let row = 0; row < rows; row++) {
      for (let column = 0; column < columns; column++) {
        const x = column * cellWidth;
        const y = motifStartY + row * cellHeight;
        drawDecorativeMotif(colorContext, motif as DecorativeMotif, x, y, cellWidth, cellHeight, false);
        drawDecorativeMotif(bumpContext, motif as DecorativeMotif, x, y, cellWidth, cellHeight, true);
      }
    }
  }

  let seed = [...`${color}:${motif}:${surfaceTexture}:${detail}:${density}`].reduce((value, character) => (value * 31 + character.charCodeAt(0)) >>> 0, 7);
  const random = () => {
    seed = (seed * 1664525 + 1013904223) >>> 0;
    return seed / 0x100000000;
  };

  if (surfaceTexture === "hammered" || surfaceTexture === "speckled" || finish === "speckled") {
    const markCount = surfaceTexture === "hammered" ? 90 * detail : 55 * detail;
    for (let index = 0; index < markCount; index++) {
      const x = random() * size;
      const y = random() * size;
      const radius = surfaceTexture === "hammered" ? 1.5 + random() * 2.5 : 1 + random() * 1.8;
      colorContext.fillStyle = index % 3 === 0 ? "rgba(255, 226, 198, 0.42)" : "rgba(71, 39, 23, 0.24)";
      colorContext.beginPath();
      colorContext.ellipse(x, y, radius * 1.35, radius, random() * Math.PI, 0, Math.PI * 2);
      colorContext.fill();
      const bump = index % 2 === 0 ? "#666666" : "#999999";
      bumpContext.fillStyle = bump;
      bumpContext.beginPath();
      bumpContext.arc(x, y, radius, 0, Math.PI * 2);
      bumpContext.fill();
    }
  }

  const colorMap = new THREE.CanvasTexture(colorCanvas);
  colorMap.colorSpace = THREE.SRGBColorSpace;
  colorMap.wrapS = THREE.RepeatWrapping;
  colorMap.wrapT = THREE.ClampToEdgeWrapping;
  colorMap.anisotropy = 4;
  const bumpMap = new THREE.CanvasTexture(bumpCanvas);
  bumpMap.wrapS = THREE.RepeatWrapping;
  bumpMap.wrapT = THREE.ClampToEdgeWrapping;
  bumpMap.anisotropy = 4;

  return { colorMap, bumpMap };
}

function Vessel({ shape, color, parameters }: { shape: PotteryShape; color: string; parameters?: PotteryParameters }) {
  const belly = clamp(parameters?.belly_ratio ?? 1, 0.65, 1.15);
  const neck = clamp(parameters?.neck_ratio ?? 0.46, 0.22, 0.75);
  const base = clamp(parameters?.base_ratio ?? 0.55, 0.3, 0.8);
  const shoulder = clamp(parameters?.shoulder_ratio ?? 0.86, 0.35, 1.15);
  const diameterCm = parameters?.diameter_cm ?? (shape === "plate" ? 30 : 24);
  const heightCm = parameters?.height_cm ?? (shape === "plate" ? 6 : 50);
  const dimensionScale = Math.max(heightCm, diameterCm);
  const diameterScale = diameterCm / dimensionScale;
  const heightScale = heightCm / dimensionScale;
  const bodyHeight = heightScale * 2;
  const verticalOffset = -bodyHeight / 2;
  const motif = parameters?.motif ?? "none";
  const surfaceTexture = parameters?.surface_texture ?? "smooth";
  const finish = parameters?.finish ?? "matte";
  const detailLevel = parameters?.detail_level ?? 3;
  const motifDensity = clamp(parameters?.motif_density ?? 3, 1, 5);
  const motifPlacement = parameters?.motif_placement ?? "full";
  const decorationBands = parameters?.decoration_bands ?? EMPTY_DECORATION_BANDS;
  const rimFlareRatio = parameters?.rim_flare_ratio ?? 1.04;
  const customProfile = parameters?.profile_points;
  const surfaceMaterial = useRef<THREE.MeshStandardMaterial>(null);
  const baseMaterial = useRef<THREE.MeshStandardMaterial>(null);

  const profile = useMemo<ProfilePoint[]>(() => {
    const defaultProfile: [number, number][] = shape === "vase"
      ? [[0, 0], [base * 0.72, 0.04], [belly * 0.82, 0.16], [belly, 0.43], [belly * shoulder, 0.63], [neck * 1.35, 0.76], [neck, 0.91], [neck * rimFlareRatio, 1]]
      : shape === "kendi"
        ? [[0, 0], [base * 0.8, 0.05], [belly * 0.78, 0.18], [belly, 0.48], [belly * 0.82, 0.72], [neck * 1.2, 0.84], [neck, 1]]
        : shape === "plate"
          ? profiles.plate
          : profiles.bowl.map(([radius, height]) => [radius, height / 0.76]);
    const source = shape === "plate"
      ? profiles.plate
      : customProfile && customProfile.length >= 6
      ? customProfile.map((point) => [point.radius_ratio, point.height_ratio] as [number, number])
      : defaultProfile;

    return source.map(([radius, height]) => ({ radius_ratio: radius, height_ratio: height }));
  }, [shape, base, belly, shoulder, neck, rimFlareRatio, customProfile]);

  const geometry = useMemo(() => {
    const points = profile.map((point) => new THREE.Vector2(point.radius_ratio * diameterScale, point.height_ratio * bodyHeight));
    const lathe = new THREE.LatheGeometry(points, 72);
    const position = lathe.attributes.position;
    const ribCount = 8 + motifDensity * 2;
    lathe.computeBoundingBox();
    const heightRange = (lathe.boundingBox?.max.y ?? 1) - (lathe.boundingBox?.min.y ?? 0) || 1;

    for (let index = 0; index < position.count; index++) {
      const x = position.getX(index);
      const y = position.getY(index);
      const z = position.getZ(index);
      const angle = Math.atan2(z, x);
      const heightRatio = (y - (lathe.boundingBox?.min.y ?? 0)) / heightRange;
      const inMotifArea = motifPlacement === "full" || heightRatio >= 0.68;
      let displacement = 0;

      if (((motif === "vertical_ribs" && inMotifArea && decorationBands.length === 0) || surfaceTexture === "ribbed")) displacement += Math.cos(angle * ribCount) * 0.018;
      if (motif === "horizontal_grooves" && inMotifArea && decorationBands.length === 0) displacement += Math.cos(heightRatio * (32 + motifDensity * 8)) * 0.01;
      if ((motif === "spiral_groove" || motif === "carved_waves") && inMotifArea && decorationBands.length === 0) displacement += Math.cos(angle * (4 + motifDensity) + heightRatio * (12 + motifDensity * 4)) * 0.014;
      if (surfaceTexture === "hammered") displacement += Math.sin(angle * 19) * Math.sin(heightRatio * 37) * 0.007;

      position.setXYZ(index, x * (1 + displacement), y, z * (1 + displacement));
    }

    position.needsUpdate = true;
    lathe.computeVertexNormals();
    return lathe;
  }, [profile, diameterScale, bodyHeight, motif, surfaceTexture, motifDensity, motifPlacement, decorationBands]);

  const baseGeometry = useMemo(() => {
    const baseRadius = getRadiusAtHeight(profile, 0) * diameterScale;
    return baseRadius > 0.001 ? new THREE.CircleGeometry(baseRadius, 72) : null;
  }, [profile, diameterScale]);
  const hasBaseCap = baseGeometry !== null;
  useEffect(() => {
    const materials = [surfaceMaterial.current, baseMaterial.current].filter(
      (material): material is THREE.MeshStandardMaterial => material !== null,
    );
    if (materials.length === 0) return;

    for (const material of materials) {
      material.map = null;
      material.bumpMap = null;
      material.color.set(color);
      material.bumpScale = 0;
      material.needsUpdate = true;
    }

    if (motif === "none" && decorationBands.length === 0 && surfaceTexture === "smooth" && finish !== "speckled") return;

    const textures = createSurfaceTextures(color, motif, surfaceTexture, finish, detailLevel, motifDensity, motifPlacement, decorationBands);
    for (const material of materials) {
      if (material === baseMaterial.current && decorationBands.length > 0) continue;
      material.color.set("#ffffff");
      material.map = textures.colorMap;
      material.bumpMap = textures.bumpMap;
      material.bumpScale = decorationBands.length > 0 || motif.endsWith("_carving") || motif.startsWith("batik_") ? 0.055 : 0.035;
      material.needsUpdate = true;
    }

    return () => {
      textures.colorMap.dispose();
      textures.bumpMap.dispose();
    };
  }, [color, motif, surfaceTexture, finish, detailLevel, motifDensity, motifPlacement, decorationBands, hasBaseCap]);
  const rimRadius = getRadiusAtHeight(profile, 1) * diameterScale * (parameters?.rim_style === "flared" ? (parameters.rim_flare_ratio ?? 1.25) : 1);
  const baseY = verticalOffset + Math.min(...profile.map((point) => point.height_ratio)) * bodyHeight;
  const rimY = verticalOffset + bodyHeight;
  const handleCount = clamp(Math.round(parameters?.handle_count ?? 0), 0, 2);
  const handleTop = clamp(parameters?.handle_top_ratio ?? 0.82, 0, 1);
  const handleBottom = clamp(parameters?.handle_bottom_ratio ?? 0.42, 0, 1);
  const handleProtrusion = clamp(parameters?.handle_protrusion_ratio ?? 0.18, 0.05, 0.8) * diameterScale;
  const handleThickness = clamp(parameters?.handle_thickness_ratio ?? 0.045, 0.01, 0.15) * diameterScale;
  const handles = useMemo(() => {
    if (handleCount === 0 || handleTop <= handleBottom) return [];
    const topRadius = getRadiusAtHeight(profile, handleTop) * diameterScale;
    const bottomRadius = getRadiusAtHeight(profile, handleBottom) * diameterScale;
    const topY = verticalOffset + bodyHeight * handleTop;
    const bottomY = verticalOffset + bodyHeight * handleBottom;
    const bend = Math.max(handleProtrusion, handleThickness * 2);

    return Array.from({ length: handleCount }, (_, index) => {
      const direction = index === 0 ? 1 : -1;
      const curve = new THREE.CatmullRomCurve3([
        new THREE.Vector3(direction * (bottomRadius - handleThickness * 0.15), bottomY, 0),
        new THREE.Vector3(direction * (bottomRadius + bend), bottomY + (topY - bottomY) * 0.28, 0),
        new THREE.Vector3(direction * (topRadius + bend), bottomY + (topY - bottomY) * 0.72, 0),
        new THREE.Vector3(direction * (topRadius - handleThickness * 0.15), topY, 0),
      ]);
      return new THREE.TubeGeometry(curve, 24, handleThickness, 8, false);
    });
  }, [handleCount, handleTop, handleBottom, handleProtrusion, handleThickness, profile, diameterScale, verticalOffset, bodyHeight]);

  const hasLid = parameters?.has_lid ?? false;
  const lidStyle = parameters?.lid_style ?? "dome";
  const lidHeight = bodyHeight * clamp(parameters?.lid_height_ratio ?? 0.18, 0.03, 0.4);
  const lidGeometry = useMemo(() => {
    if (!hasLid) return null;
    const r = Math.max(0.08, rimRadius);
    const h = Math.max(0.04, lidHeight);
    const lidProfile: [number, number][] = lidStyle === "flat"
      ? [[0, 0], [r, 0], [r * 1.02, h * 0.12], [r * 0.8, h * 0.12], [r * 0.55, h * 0.2], [0, h * 0.2]]
      : lidStyle === "stepped"
        ? [[0, 0], [r, 0], [r, h * 0.12], [r * 0.82, h * 0.12], [r * 0.82, h * 0.32], [r * 0.55, h * 0.32], [r * 0.55, h * 0.48], [0, h * 0.48]]
        : [[0, 0], [r, 0], [r * 0.96, h * 0.18], [r * 0.82, h * 0.45], [r * 0.58, h * 0.76], [r * 0.3, h * 0.94], [0, h]];
    return new THREE.LatheGeometry(lidProfile.map(([radius, height]) => new THREE.Vector2(radius, height)), 72);
  }, [hasLid, lidStyle, lidHeight, rimRadius]);

  const lidCrown = lidStyle === "dome" ? lidHeight : lidStyle === "stepped" ? lidHeight * 0.48 : lidHeight * 0.2;
  const lidY = rimY - Math.max(0.01, bodyHeight * 0.01);
  const knobRadius = hasLid ? rimRadius * clamp(parameters?.lid_knob_ratio ?? 0.08, 0, 0.25) : 0;
  const roughness = finish === "gloss" ? 0.2 : finish === "satin" ? 0.36 : 0.72;

  return <group>
    <mesh geometry={geometry} position={[0, verticalOffset, 0]} castShadow receiveShadow>
      <meshStandardMaterial ref={surfaceMaterial} color={color} roughness={roughness} metalness={0.01} side={THREE.DoubleSide} />
    </mesh>
    {baseGeometry && <mesh geometry={baseGeometry} position={[0, baseY, 0]} rotation={[-Math.PI / 2, 0, 0]} castShadow receiveShadow><meshStandardMaterial ref={baseMaterial} color={color} roughness={roughness} metalness={0.01} side={THREE.DoubleSide} /></mesh>}
    {parameters?.rim_style !== "sharp" && <mesh position={[0, rimY, 0]} rotation={[Math.PI / 2, 0, 0]} castShadow><torusGeometry args={[Math.max(0.12, rimRadius), parameters?.rim_style === "rolled" ? 0.035 : 0.018, 8, 56]} /><meshStandardMaterial color={color} roughness={roughness} /></mesh>}
    {parameters?.foot_style === "ring" && <mesh position={[0, verticalOffset + 0.04, 0]} rotation={[Math.PI / 2, 0, 0]} castShadow><torusGeometry args={[Math.max(0.14, (parameters.base_ratio ?? 0.5) * diameterScale * 0.76), 0.025, 8, 48]} /><meshStandardMaterial color={color} roughness={roughness} /></mesh>}
    {parameters?.foot_style === "pedestal" && <mesh position={[0, verticalOffset - 0.01, 0]} castShadow><cylinderGeometry args={[Math.max(0.13, (parameters.base_ratio ?? 0.5) * diameterScale * 0.65), Math.max(0.16, (parameters.base_ratio ?? 0.5) * diameterScale * 0.75), Math.max(0.07, (parameters.foot_height_ratio ?? 0.08) * heightScale), 48]} /><meshStandardMaterial color={color} roughness={roughness} /></mesh>}
    {handles.map((handleGeometry, index) => <mesh key={`handle-${index}`} geometry={handleGeometry} castShadow receiveShadow><meshStandardMaterial color={color} roughness={roughness} /></mesh>)}
    {shape === "kendi" && (parameters?.spout_ratio ?? 0) > 0.08 && <mesh position={[0.42 * diameterScale, verticalOffset + heightScale * 1.13, 0]} rotation={[0, 0, -0.88]} castShadow><cylinderGeometry args={[0.055 * diameterScale, 0.12 * diameterScale, 0.34 * diameterScale, 20]} /><meshStandardMaterial color={color} roughness={roughness} /></mesh>}
    {lidGeometry && <mesh geometry={lidGeometry} position={[0, lidY, 0]} castShadow receiveShadow><meshStandardMaterial color={color} roughness={roughness} /></mesh>}
    {knobRadius > 0 && <mesh position={[0, lidY + lidCrown + knobRadius * 0.55, 0]} castShadow><sphereGeometry args={[knobRadius, 16, 12]} /><meshStandardMaterial color={color} roughness={roughness} /></mesh>}
  </group>;
}

export default function PotteryViewer({ shape = "vase", color = "#ad563f", className, background = "#e1e9df", parameters }: PotteryViewerProps) {
  const generatedShape = parameters?.shape_type === "kendi"
    ? "kendi"
    : parameters?.shape_type === "mangkuk"
      ? "bowl"
      : parameters?.shape_type === "piring"
        ? "plate"
        : parameters?.shape_type === "pot"
          ? "kendi"
          : shape;
  const heightCm = parameters?.height_cm ?? (generatedShape === "plate" ? 6 : 50);
  const diameterCm = parameters?.diameter_cm ?? (generatedShape === "plate" ? 30 : 24);
  const shadowY = -(heightCm / Math.max(heightCm, diameterCm)) - 0.03;

  return (
    <div className={className} style={{ position: "relative" }}>
      <Canvas shadows dpr={[1, 1.5]} style={{ position: "absolute", inset: 0 }} camera={{ position: [3, 2.25, 4.4], fov: 34 }} aria-label="Model gerabah tiga dimensi, dapat diputar dengan mouse atau sentuhan">
        <color attach="background" args={[background]} />
        <ambientLight intensity={1.05} />
        <directionalLight position={[3, 5, 4]} intensity={2.1} castShadow shadow-mapSize={[1024, 1024]} />
        <directionalLight position={[-3, 1, -3]} intensity={0.7} color="#e4c487" />
        <Vessel shape={generatedShape} color={parameters?.color_hex ?? color} parameters={parameters} />
        <ContactShadows position={[0, shadowY, 0]} opacity={0.27} blur={2.4} scale={4} far={3} />
        <OrbitControls enablePan={false} minDistance={3} maxDistance={7} minPolarAngle={0.5} maxPolarAngle={2.35} />
      </Canvas>
    </div>
  );
}
