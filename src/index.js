/**
 * Editor entry point.
 */

import { registerFormat } from './format';
import { registerPreview } from './preview';

import './editor.scss';

registerFormat();
registerPreview();
