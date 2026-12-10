import styles from './FeatureList.module.css';

// A feature takes its heading and body from MDX, so Docusaurus resolves the
// links in both the way it does in any other Markdown.
export const Feature = ({ children }) => <div className={styles.feature}>{children}</div>;

const FeatureList = ({ children }) => <div className={styles.featureList}>{children}</div>;

export default FeatureList;
