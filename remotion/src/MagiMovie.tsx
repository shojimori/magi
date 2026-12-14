import React from 'react';
import {AbsoluteFill, Audio, Img, Sequence, continueRender, delayRender, interpolate, staticFile, useCurrentFrame, useVideoConfig} from 'remotion';

export type Cut = {
  src: string;
  duration: number;
  transition: string;
  transition_sec: number;
  dialogue: string;
  dialogue_pos: string;
  dialogue_color: string;
  dialogue_bg: string;
  dialogue_bg_opacity: number;
  dialogue_size: number;
  dialogue_font?: string;
  dialogue_shadow?: boolean;
  dialogue_shadow_color?: string;
  dialogue_outline?: boolean;
  dialogue_outline_color?: string;
};
export type MagiMovieProps = {
  title: string;
  width: number;
  height: number;
  fps: number;
  subtitles: boolean;
  cuts: Cut[];
  bgm?: string;
  bgm_volume?: number;
};

const hexRgb = (h: string) => {
  const m = /^#([0-9a-f]{6})$/i.exec(h || '');
  if (!m) return '0,0,0';
  const n = parseInt(m[1], 16);
  return `${(n >> 16) & 255},${(n >> 8) & 255},${n & 255}`;
};

const FONT_STACKS: Record<string, string> = {
  notosansjp: "'Noto Sans JP','Hiragino Kaku Gothic ProN','Yu Gothic',Meiryo,sans-serif",
  notoserifjp: "'Noto Serif JP','Yu Mincho','Hiragino Mincho ProN',serif",
  notosansmono: "'Noto Sans Mono','Noto Sans JP',ui-monospace,Menlo,Consolas,monospace",
  notosans: "'Noto Sans','Noto Sans JP',sans-serif",
  notoserif: "'Noto Serif','Noto Serif JP',serif",
  notosansmonocjkjp: "'Noto Sans Mono CJK JP','Noto Sans Mono',ui-monospace,Menlo,Consolas,monospace",
  zenmarugothic: "'Zen Maru Gothic','Noto Sans JP',sans-serif",
  mplusrounded: "'M PLUS Rounded 1c','Noto Sans JP',sans-serif",
  kosugimaru: "'Kosugi Maru','Noto Sans JP',sans-serif",
  hachimarupop: "'Hachi Maru Pop','Noto Sans JP',sans-serif",
  mochiypopone: "'Mochiy Pop One','Noto Sans JP',sans-serif",
  kiwimaru: "'Kiwi Maru','Noto Sans JP',serif",
  yuseimagic: "'Yusei Magic','Noto Sans JP',sans-serif",
  kaiseidecol: "'Kaisei Decol','Noto Sans JP',serif",
  mplus1p: "'M PLUS 1p','Noto Sans JP',sans-serif",
  bizudpgothic: "'BIZ UDPGothic','Noto Sans JP',sans-serif",
  delagothicone: "'Dela Gothic One','Noto Sans JP',sans-serif",
  darumadrop: "'Darumadrop One','Noto Sans JP',sans-serif",
  dotgothic16: "'DotGothic16','Noto Sans JP',sans-serif",
  kleeone: "'Klee One','Noto Sans JP',sans-serif",
  yomogi: "'Yomogi','Noto Sans JP',sans-serif",
  zenkurenaido: "'Zen Kurenaido','Noto Sans JP',sans-serif",
  yujisyuku: "'Yuji Syuku','Noto Sans JP',serif",
  yujiboku: "'Yuji Boku','Noto Sans JP',serif",
  yujimai: "'Yuji Mai','Noto Sans JP',serif",
  newtegomin: "'New Tegomin','Noto Sans JP',serif",
  reggaeone: "'Reggae One','Noto Sans JP',sans-serif",
  rampartone: "'Rampart One','Noto Sans JP',sans-serif",
  shipporiminchob1: "'Shippori Mincho B1','Noto Sans JP',serif",
  zenoldmincho: "'Zen Old Mincho','Noto Sans JP',serif",
};
const fontStack = (k?: string) => (k && Object.prototype.hasOwnProperty.call(FONT_STACKS, k) ? FONT_STACKS[k] : '') || /* notoNamesAllowlist: 'constructor' must not resolve via prototype */ "'Hiragino Kaku Gothic ProN','Yu Gothic',Meiryo,sans-serif";
// Load the self-hosted Noto subsets (public/fonts) before rendering frames.
const useNotoFonts = (cuts: Cut[]) => {
  const [handle] = React.useState(() => delayRender('noto-fonts'));
  React.useEffect(() => {
    const families = [...new Set(cuts.map((c) => c.dialogue_font).filter((k) => k && Object.prototype.hasOwnProperty.call(FONT_STACKS, k)))]; /* notoNamesAllowlist: tampered 'notoevil' must not load font "undefined" */
    if (!families.length) { continueRender(handle); return; }
    const extraKeys = ['zenmarugothic','mplusrounded','kosugimaru','hachimarupop','mochiypopone','kiwimaru','yuseimagic','kaiseidecol','mplus1p','bizudpgothic','delagothicone','darumadrop','dotgothic16','kleeone','yomogi','zenkurenaido','yujisyuku','yujiboku','yujimai','newtegomin','reggaeone','rampartone','shipporiminchob1','zenoldmincho'];
    for (const href of ['fonts/noto.css', ...families.filter((k) => extraKeys.includes(k as string)).map((k) => `fonts/extra/${k}.css`)]) {
      const link = document.createElement('link');
      link.rel = 'stylesheet';
      link.href = staticFile(href);
      document.head.appendChild(link);
    }
    const names: Record<string, string> = {notosansjp: 'Noto Sans JP', notoserifjp: 'Noto Serif JP', notosansmono: 'Noto Sans Mono', notosans: 'Noto Sans', notoserif: 'Noto Serif', notosansmonocjkjp: 'Noto Sans Mono CJK JP', zenmarugothic: 'Zen Maru Gothic', mplusrounded: 'M PLUS Rounded 1c', kosugimaru: 'Kosugi Maru', hachimarupop: 'Hachi Maru Pop', mochiypopone: 'Mochiy Pop One', kiwimaru: 'Kiwi Maru', yuseimagic: 'Yusei Magic', kaiseidecol: 'Kaisei Decol', mplus1p: 'M PLUS 1p', bizudpgothic: 'BIZ UDPGothic', delagothicone: 'Dela Gothic One', darumadrop: 'Darumadrop One', dotgothic16: 'DotGothic16', kleeone: 'Klee One', yomogi: 'Yomogi', zenkurenaido: 'Zen Kurenaido', yujisyuku: 'Yuji Syuku', yujiboku: 'Yuji Boku', yujimai: 'Yuji Mai', newtegomin: 'New Tegomin', reggaeone: 'Reggae One', rampartone: 'Rampart One', shipporiminchob1: 'Shippori Mincho B1', zenoldmincho: 'Zen Old Mincho'};
    const text = cuts.map((c) => c.dialogue).join('') || '字幕';
    Promise.all(families.flatMap((k) => ['400', '700'].map((w) => document.fonts.load(`${w} 32px "${names[k as string]}"`, text))))
      .then(() => document.fonts.ready)
      .catch(() => undefined)
      .then(() => continueRender(handle));
  }, []);
};

const posStyle = (pos: string): React.CSSProperties => {
  const base: React.CSSProperties = {position: 'absolute', maxWidth: '86%', padding: '0.35em 0.7em', borderRadius: 12, lineHeight: 1.35, whiteSpace: 'pre-wrap', textAlign: 'center', fontWeight: 700};
  switch (pos) {
    case 'top': return {...base, top: '6%', left: '50%', transform: 'translateX(-50%)'};
    case 'center': return {...base, top: '50%', left: '50%', transform: 'translate(-50%,-50%)'};
    case 'bottom-left': return {...base, bottom: '6%', left: '5%', textAlign: 'left'};
    case 'bottom-right': return {...base, bottom: '6%', right: '5%', textAlign: 'right'};
    case 'top-left': return {...base, top: '6%', left: '5%', textAlign: 'left'};
    case 'top-right': return {...base, top: '6%', right: '5%', textAlign: 'right'};
    default: return {...base, bottom: '6%', left: '50%', transform: 'translateX(-50%)'};
  }
};

// One cut. The transition into the *next* cut happens at the tail of this
// cut's span: the next cut is rendered on top by its own Sequence starting
// transition_sec early, clipped by the wipe progress computed here via
// the `enter` prop (transition of the previous cut).
// dialogueShadowOutline: fixed renderer-side formula, font-size relative
// (mirrors the movie editor preview). Off by default -> no visual change.
const dialogueFx = (cut: Cut, scale: number): React.CSSProperties => {
  const fs = cut.dialogue_size * scale;
  const hex = (v?: string) => (v && /^#[0-9a-f]{6}$/i.test(v) ? v : '#000000');
  const ow = Math.max(1, Math.round(fs * 0.045));
  const off = Math.max(2, Math.round(fs * 0.06));
  const parts: string[] = [];
  if (cut.dialogue_outline) {
    const col = hex(cut.dialogue_outline_color);
    for (const [dx, dy] of [[ow, 0], [-ow, 0], [0, ow], [0, -ow], [ow, ow], [-ow, -ow], [ow, -ow], [-ow, ow]]) parts.push(`${dx}px ${dy}px 0 ${col}`);
  }
  if (cut.dialogue_shadow) parts.push(`${off}px ${off}px ${off}px ${hex(cut.dialogue_shadow_color)}`);
  const fx: React.CSSProperties = {};
  if (parts.length) fx.textShadow = parts.join(',');
  if (cut.dialogue_outline) fx.WebkitTextStroke = `${Math.max(1, Math.round(ow * 0.7))}px ${hex(cut.dialogue_outline_color)}`;
  return fx;
};

const CutView: React.FC<{cut: Cut; enter: {type: string; frames: number} | null; exit: {type: string; frames: number} | null; durationFrames: number; subtitles: boolean; scale: number}> = ({cut, enter, exit, durationFrames, subtitles, scale}) => {
  const frame = useCurrentFrame();
  let clipPath: string | undefined;
  let opacity = 1;
  let transform = '';
  let overlay: string | null = null;
  let overlayOpacity = 0;
  if (enter && enter.frames > 0 && enter.type !== 'cut') {
    const q = interpolate(frame, [0, enter.frames], [0, 1], {extrapolateLeft: 'clamp', extrapolateRight: 'clamp'});
    const p = q * 100;
    const t = enter.type;
    if (t === 'fade') opacity = q;
    else if (t === 'dip-black' || t === 'dip-white') {
      overlay = t === 'dip-black' ? '#000' : '#fff';
      overlayOpacity = q < 0.5 ? q * 2 : (1 - q) * 2;
      opacity = q < 0.5 ? 0 : 1;
    }
    else if (t === 'wipe-left') clipPath = `inset(0 ${100 - p}% 0 0)`;
    else if (t === 'wipe-right') clipPath = `inset(0 0 0 ${100 - p}%)`;
    else if (t === 'wipe-up') clipPath = `inset(${100 - p}% 0 0 0)`;
    else if (t === 'wipe-down') clipPath = `inset(0 0 ${100 - p}% 0)`;
    else if (t === 'wipe-diagonal') clipPath = `polygon(0 0,${p * 2}% 0,0 ${p * 2}%)`;
    else if (t === 'wipe-center-h') clipPath = `inset(0 ${50 - p / 2}% 0 ${50 - p / 2}%)`;
    else if (t === 'wipe-center-v') clipPath = `inset(${50 - p / 2}% 0 ${50 - p / 2}% 0)`;
    else if (t === 'wipe-clock') {
      let pts = '50% 50%';
      const steps = Math.max(1, Math.ceil(q * 24));
      for (let k = 0; k <= steps; k++) {
        const ang = ((-90 + 360 * q * k / steps) * Math.PI) / 180;
        pts += `,${(50 + 80 * Math.cos(ang)).toFixed(1)}% ${(50 + 80 * Math.sin(ang)).toFixed(1)}%`;
      }
      clipPath = `polygon(${pts})`;
    }
    else if (t === 'iris-circle') clipPath = `circle(${q * 75}% at 50% 50%)`;
    else if (t === 'iris-diamond') clipPath = `polygon(50% ${50 - q * 75}%,${50 + q * 75}% 50%,50% ${50 + q * 75}%,${50 - q * 75}% 50%)`;
    else if (t === 'iris-box') clipPath = `inset(${50 - p / 2}% ${50 - p / 2}%)`;
    else if (t === 'slide-left') transform = `translateX(${(1 - q) * 100}%)`;
    else if (t === 'slide-right') transform = `translateX(${-(1 - q) * 100}%)`;
    else if (t === 'slide-up') transform = `translateY(${(1 - q) * 100}%)`;
    else if (t === 'slide-down') transform = `translateY(${-(1 - q) * 100}%)`;
    else if (t === 'zoom-in') { transform = `scale(${0.55 + 0.45 * q})`; opacity = Math.min(1, q * 2); }
    else if (t === 'zoom-out') { transform = `scale(${1.6 - 0.6 * q})`; opacity = Math.min(1, q * 2); }
  }
  // Outgoing push for slide transitions (matches the editor preview).
  if (exit && exit.frames > 0 && exit.type.startsWith('slide-')) {
    const endFrame = (enter ? enter.frames : 0) + durationFrames;
    const q = interpolate(frame, [endFrame - exit.frames, endFrame], [0, 1], {extrapolateLeft: 'clamp', extrapolateRight: 'clamp'});
    if (exit.type === 'slide-left') transform = `translateX(${-q * 100}%)`;
    else if (exit.type === 'slide-right') transform = `translateX(${q * 100}%)`;
    else if (exit.type === 'slide-up') transform = `translateY(${-q * 100}%)`;
    else if (exit.type === 'slide-down') transform = `translateY(${q * 100}%)`;
  }
  // Gentle ken-burns so still cuts feel like a movie.
  const zoom = interpolate(frame, [0, Math.max(1, cut.duration * 30)], [1, 1.04], {extrapolateRight: 'clamp'});
  return (
    <>
    <AbsoluteFill style={{backgroundColor: '#000', clipPath, opacity, transform}}>
      {cut.src ? (
        <Img src={staticFile(cut.src)} style={{width: '100%', height: '100%', objectFit: 'cover', transform: `scale(${zoom})`}} />
      ) : null}
      {subtitles && cut.dialogue ? (
        <div style={{...posStyle(cut.dialogue_pos), fontFamily: fontStack(cut.dialogue_font), color: cut.dialogue_color, fontSize: cut.dialogue_size * scale, background: `rgba(${hexRgb(cut.dialogue_bg)},${cut.dialogue_bg_opacity})`, ...dialogueFx(cut, scale)}}>
          {cut.dialogue}
        </div>
      ) : null}
    </AbsoluteFill>
    {overlay ? <AbsoluteFill style={{backgroundColor: overlay, opacity: overlayOpacity}} /> : null}
    </>
  );
};

export const MagiMovie: React.FC<MagiMovieProps> = (props) => {
  useNotoFonts(props.cuts);
  const {fps, width} = useVideoConfig();
  const scale = width / 960; // dialogue_size is authored against ~960px-wide stage
  let start = 0;
  const seqs: React.ReactNode[] = [];
  props.cuts.forEach((cut, i) => {
    const durFrames = Math.max(1, Math.round(cut.duration * fps));
    const prev = props.cuts[i - 1];
    const enterFrames = prev && prev.transition !== 'cut' ? Math.min(Math.round((prev.transition_sec || 0) * fps), durFrames, Math.max(1, Math.round(prev.duration * fps))) : 0;
    const from = Math.max(0, start - enterFrames);
    seqs.push(
      <Sequence key={i} from={from} durationInFrames={durFrames + enterFrames}>
        <CutView cut={cut} enter={enterFrames > 0 ? {type: prev.transition, frames: enterFrames} : null} exit={cut.transition !== 'cut' && i < props.cuts.length - 1 ? {type: cut.transition, frames: Math.min(Math.round((cut.transition_sec || 0) * fps), durFrames)} : null} durationFrames={durFrames} subtitles={props.subtitles} scale={scale} />
      </Sequence>,
    );
    start += durFrames;
  });
  return (
    <AbsoluteFill style={{backgroundColor: '#000'}}>
      {props.bgm ? (
        <Audio src={staticFile(props.bgm)} volume={typeof props.bgm_volume === 'number' && props.bgm_volume >= 0 && props.bgm_volume <= 1 ? props.bgm_volume : 0.4} loop />
      ) : null}
      {seqs}
    </AbsoluteFill>
  );
};

export const totalFrames = (props: MagiMovieProps) =>
  Math.max(1, props.cuts.reduce((a, c) => a + Math.max(1, Math.round(c.duration * props.fps)), 0));
