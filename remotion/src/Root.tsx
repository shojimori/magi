import React from 'react';
import {Composition} from 'remotion';
import {MagiMovie, totalFrames, type MagiMovieProps} from './MagiMovie';

const defaultProps: MagiMovieProps = {
  title: '',
  width: 1920,
  height: 1080,
  fps: 30,
  subtitles: true,
  cuts: [{src: '', duration: 2, transition: 'cut', transition_sec: 0.5, dialogue: '', dialogue_pos: 'bottom', dialogue_color: '#ffffff', dialogue_bg: '#000000', dialogue_bg_opacity: 0.55, dialogue_size: 28, dialogue_font: ''}],
};

export const Root: React.FC = () => (
  <Composition
    id="MagiMovie"
    component={MagiMovie}
    durationInFrames={60}
    fps={30}
    width={1920}
    height={1080}
    defaultProps={defaultProps}
    calculateMetadata={({props}) => ({
      durationInFrames: totalFrames(props),
      fps: props.fps,
      width: props.width,
      height: props.height,
    })}
  />
);
