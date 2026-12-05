"use client";

import { ContactShadows, OrbitControls } from "@react-three/drei";
import { Canvas } from "@react-three/fiber";
import { useMemo } from "react";
import * as THREE from "three";

type PotteryShape = "vase" | "kendi" | "bowl";
type PotteryParameters = {
  shape_type?: string;
  height_cm?: number;
  diameter_cm?: number;
  neck_ratio?: number;
  belly_ratio?: number;
  base_ratio?: number;
  shoulder_ratio?: number;
  foot_height_ratio?: number;
  rim_flare_ratio?: number;
  wall_thickness_ratio?: number;
  color_hex?: string;
  finish?: string;
  motif?: string;
  surface_texture?: string;
  rim_style?: string;
  foot_style?: string;
  handle_count?: number;
  spout_ratio?: number;
  detail_level?: number;
  profile_points?: { height_ratio: number; radius_ratio: number }[];
};
type PotteryViewerProps = { shape?: PotteryShape; color?: string; className?: string; background?: string; parameters?: PotteryParameters };

const profiles: Record<PotteryShape, [number, number][]> = {
  vase: [[0, 0], [0.23, 0.02], [0.37, 0.1], [0.48, 0.32], [0.52, 0.62], [0.44, 0.88], [0.29, 1.08], [0.24, 1.36], [0.27, 1.53], [0.22, 1.55]],
  kendi: [[0, 0], [0.24, 0.03], [0.43, 0.14], [0.57, 0.38], [0.58, 0.68], [0.46, 0.92], [0.28, 1.05], [0.18, 1.02], [0.15, 1.2], [0.18, 1.26]],
  bowl: [[0, 0.06], [0.29, 0.04], [0.56, 0.1], [0.77, 0.25], [0.88, 0.5], [0.9, 0.72], [0.83, 0.76]],
};

function Vessel({ shape, color, parameters }: { shape: PotteryShape; color: string; parameters?: PotteryParameters }) {
  const geometry = useMemo(() => {
    const belly = Math.min(1.15, Math.max(0.65, parameters?.belly_ratio ?? 1));
    const neck = Math.min(0.75, Math.max(0.22, parameters?.neck_ratio ?? 0.46));
    const base = Math.min(0.8, Math.max(0.3, parameters?.base_ratio ?? 0.55));
    const shoulder = Math.min(1.15, Math.max(0.35, parameters?.shoulder_ratio ?? 0.86));
    const diameterScale = Math.min(1.8, Math.max(0.65, (parameters?.diameter_cm ?? 24) / 24));
    const heightScale = Math.min(2.2, Math.max(0.65, (parameters?.height_cm ?? 50) / 50));
    const defaultProfile = shape === "vase"
      ? [[0, 0], [base * 0.72, 0.04], [belly * 0.82, 0.16], [belly, 0.43], [belly * shoulder, 0.63], [neck * 1.35, 0.76], [neck, 0.91], [neck * (parameters?.rim_flare_ratio ?? 1.04), 1]]
      : shape === "kendi"
        ? [[0, 0], [base * 0.8, 0.05], [belly * 0.78, 0.18], [belly, 0.48], [belly * 0.82, 0.72], [neck * 1.2, 0.84], [neck, 1]]
        : profiles.bowl.map(([radius, height]) => [radius, height / 0.76]);
    const source = parameters?.profile_points && parameters.profile_points.length >= 6
      ? parameters.profile_points.map((point) => [point.radius_ratio, point.height_ratio])
      : defaultProfile;
    const points = source.map(([radius, height]) => new THREE.Vector2(radius * diameterScale, height * 1.55 * heightScale));
    const lathe = new THREE.LatheGeometry(points, 72);
    const position = lathe.attributes.position;
    const ribCount = 8 + (parameters?.detail_level ?? 3) * 2;
    const motif = parameters?.motif ?? "none";
    const texture = parameters?.surface_texture ?? "smooth";
    const bounds = lathe.boundingBox ?? (lathe.computeBoundingBox(), lathe.boundingBox);
    const heightRange = (bounds?.max.y ?? 1) - (bounds?.min.y ?? 0) || 1;

    for (let index = 0; index < position.count; index++) {
      const x = position.getX(index);
      const y = position.getY(index);
      const z = position.getZ(index);
      const angle = Math.atan2(z, x);
      const heightRatio = (y - (bounds?.min.y ?? 0)) / heightRange;
      let displacement = 0;

      if (motif === "vertical_ribs" || texture === "ribbed") displacement += Math.cos(angle * ribCount) * 0.025;
      if (motif === "horizontal_grooves") displacement += Math.cos(heightRatio * 58) * 0.012;
      if (motif === "spiral_groove" || motif === "carved_waves") displacement += Math.cos(angle * 7 + heightRatio * 24) * 0.018;
      if (texture === "hammered") displacement += Math.sin(angle * 19) * Math.sin(heightRatio * 37) * 0.009;

      position.setXYZ(index, x * (1 + displacement), y, z * (1 + displacement));
    }

    position.needsUpdate = true;
    lathe.computeVertexNormals();
    return lathe;
  }, [shape, parameters]);

  const diameterScale = Math.min(1.8, Math.max(0.65, (parameters?.diameter_cm ?? 24) / 24));
  const heightScale = Math.min(2.2, Math.max(0.65, (parameters?.height_cm ?? 50) / 50));
  const verticalOffset = shape === "bowl" ? -0.45 : -0.78;
  const profile = parameters?.profile_points;
  const rimRadius = ((profile?.at(-1)?.radius_ratio ?? parameters?.neck_ratio ?? 0.42) * diameterScale) * (parameters?.rim_style === "flared" ? (parameters.rim_flare_ratio ?? 1.25) : 1);
  const rimY = verticalOffset + 1.55 * heightScale;
  const handleCount = shape === "kendi" ? Math.min(2, parameters?.handle_count ?? 0) : 0;
  const finish = parameters?.finish ?? "matte";
  const roughness = finish === "gloss" ? 0.2 : finish === "satin" ? 0.36 : 0.72;

  return <group>
    <mesh geometry={geometry} position={[0, verticalOffset, 0]} castShadow receiveShadow>
      <meshStandardMaterial color={color} roughness={roughness} metalness={0.01} />
    </mesh>
    {parameters?.rim_style !== "sharp" && <mesh position={[0, rimY, 0]} rotation={[Math.PI / 2, 0, 0]} castShadow><torusGeometry args={[Math.max(0.12, rimRadius), parameters?.rim_style === "rolled" ? 0.035 : 0.018, 8, 56]} /><meshStandardMaterial color={color} roughness={roughness} /></mesh>}
    {parameters?.foot_style === "ring" && <mesh position={[0, verticalOffset + 0.04, 0]} rotation={[Math.PI / 2, 0, 0]} castShadow><torusGeometry args={[Math.max(0.14, (parameters.base_ratio ?? 0.5) * diameterScale * 0.76), 0.025, 8, 48]} /><meshStandardMaterial color={color} roughness={roughness} /></mesh>}
    {parameters?.foot_style === "pedestal" && <mesh position={[0, verticalOffset - 0.01, 0]} castShadow><cylinderGeometry args={[Math.max(0.13, (parameters.base_ratio ?? 0.5) * diameterScale * 0.65), Math.max(0.16, (parameters.base_ratio ?? 0.5) * diameterScale * 0.75), Math.max(0.07, (parameters.foot_height_ratio ?? 0.08) * heightScale), 48]} /><meshStandardMaterial color={color} roughness={roughness} /></mesh>}
    {Array.from({ length: handleCount }, (_, index) => <mesh key={`handle-${index}`} position={[index === 0 ? 0.48 : -0.48, verticalOffset + heightScale * 1.08, 0]} rotation={[0, index === 0 ? 0 : Math.PI, 0]} castShadow><torusGeometry args={[0.17 * diameterScale, 0.035, 10, 32]} /><meshStandardMaterial color={color} roughness={roughness} /></mesh>)}
    {shape === "kendi" && (parameters?.spout_ratio ?? 0) > 0.08 && <mesh position={[0.42 * diameterScale, verticalOffset + heightScale * 1.13, 0]} rotation={[0, 0, -0.88]} castShadow><cylinderGeometry args={[0.055 * diameterScale, 0.12 * diameterScale, 0.34 * diameterScale, 20]} /><meshStandardMaterial color={color} roughness={roughness} /></mesh>}
  </group>;
}

export default function PotteryViewer({ shape = "vase", color = "#ad563f", className, background = "#e1e9df", parameters }: PotteryViewerProps) {
  const generatedShape = parameters?.shape_type === "kendi"
    ? "kendi"
    : parameters?.shape_type === "mangkuk"
      ? "bowl"
      : parameters?.shape_type === "pot"
        ? "kendi"
        : shape;

  return (
    <div className={className} style={{ position: "relative" }}>
      <Canvas shadows dpr={[1, 1.6]} style={{ position: "absolute", inset: 0 }} camera={{ position: [3, 2.25, 4.4], fov: 34 }} aria-label="Model gerabah tiga dimensi, dapat diputar dengan mouse atau sentuhan">
        <color attach="background" args={[background]} />
        <ambientLight intensity={1.05} />
        <directionalLight position={[3, 5, 4]} intensity={2.1} castShadow shadow-mapSize={[1024, 1024]} />
        <directionalLight position={[-3, 1, -3]} intensity={0.7} color="#e4c487" />
        <Vessel shape={generatedShape} color={parameters?.color_hex ?? color} parameters={parameters} />
        <ContactShadows position={[0, -0.81, 0]} opacity={0.27} blur={2.4} scale={4} far={3} />
        <OrbitControls enablePan={false} minDistance={3} maxDistance={7} minPolarAngle={0.5} maxPolarAngle={2.35} />
      </Canvas>
    </div>
  );
}