import { useEffect, useState } from 'react';
import Img from '@theme/MDXComponents/Img';
import { isSvgUrl, prefersReducedMotion, useStillSvg } from '@site/src/animation';
import styles from './PausableImage.module.css';

const COLOR_MODE_SUFFIX = /#gh-(light|dark)-mode-only$/;

// A Markdown image with a color mode suffix is a diagram, which has no
// animation to pause.
export const isColorModeImage = (src) => COLOR_MODE_SUFFIX.test(String(src));

const PausableImage = (props) => {
  const { src, alt } = props;
  const colorMode = isColorModeImage(src);
  const stillSrc = useStillSvg(colorMode ? null : src);
  const [paused, setPaused] = useState(false);

  // An image can only start paused once its still copy exists.
  useEffect(() => {
    if (stillSrc) {
      setPaused(prefersReducedMotion());
    }
  }, [stillSrc]);

  // A diagram shrinks to the width of the column, so it links to the full
  // size file, where a phone can zoom in.
  if (colorMode) {
    return (
      <a className={styles.fullSize} href={src.replace(COLOR_MODE_SUFFIX, '')} target="_blank" rel="noopener" aria-label={`${alt} Opens the full size diagram.`}>
        <Img {...props} />
      </a>
    );
  }

  if (!isSvgUrl(src)) {
    return <Img {...props} />;
  }

  // The wrapper renders before the SVG loads, so the image isn't remounted
  // and restarted when the button appears.
  return (
    <span className={stillSrc ? `${styles.pausableImage} ${styles.terminal}` : styles.pausableImage}>
      <Img {...props} src={paused && stillSrc ? stillSrc : src} />
      {stillSrc && (
        <button type="button" className="button button--secondary button--sm" onClick={() => setPaused(!paused)}>
          {paused ? 'Play animation' : 'Pause animation'}
        </button>
      )}
    </span>
  );
};

export default PausableImage;
