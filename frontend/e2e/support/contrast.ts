import type { Locator, Page } from '@playwright/test';
import { boxOf } from './geometry';

interface Area {
  x: number;
  y: number;
  width: number;
  height: number;
}

/** The part of the body its text and icons fill, clear of the round corners, where the page shows. */
export async function textAreaOf(body: Locator): Promise<Area> {
  const { x, y, width, height } = await boxOf(body);
  const padding = await body.evaluate((element) => parseFloat(getComputedStyle(element).padding));
  return {
    x: x + padding,
    y: y + padding,
    width: width - 2 * padding,
    height: height - 2 * padding,
  };
}

/** The page under `clip` with everything `hidden` matches left out, as a base64 PNG. */
export async function shootWithout(page: Page, hidden: string, clip: Area): Promise<string> {
  const style = `${hidden} { visibility: hidden !important; }`;
  const picture = await page.screenshot({ clip, style, animations: 'disabled' });
  return picture.toString('base64');
}

/** The element's text colour against the brightest pixel of `picture`. */
export function contrastOverBrightest(element: Locator, picture: string): Promise<number> {
  return element.evaluate(async (node, encoded) => {
    const image = new Image();
    image.src = `data:image/png;base64,${encoded}`;
    await image.decode();
    const canvas = document.createElement('canvas');
    canvas.width = image.width;
    canvas.height = image.height;
    const context = canvas.getContext('2d', { willReadFrequently: true })!;
    context.drawImage(image, 0, 0);

    const luminance = ([red, green, blue]: number[]): number => {
      const [linearRed, linearGreen, linearBlue] = [red, green, blue].map((channel) => {
        const share = channel / 255;
        return share <= 0.04045 ? share / 12.92 : ((share + 0.055) / 1.055) ** 2.4;
      });
      return 0.2126 * linearRed + 0.7152 * linearGreen + 0.0722 * linearBlue;
    };

    const { data } = context.getImageData(0, 0, canvas.width, canvas.height);
    let brightest = [0, 0, 0];
    let behind = 0;
    for (let offset = 0; offset < data.length; offset += 4) {
      const pixel = [data[offset], data[offset + 1], data[offset + 2]];
      const light = luminance(pixel);
      if (light > behind) {
        brightest = pixel;
        behind = light;
      }
    }

    context.fillStyle = `rgb(${brightest.join(' ')})`;
    context.fillRect(0, 0, 1, 1);
    context.fillStyle = getComputedStyle(node).color;
    context.fillRect(0, 0, 1, 1);
    const text = luminance([...context.getImageData(0, 0, 1, 1).data]);
    return (Math.max(text, behind) + 0.05) / (Math.min(text, behind) + 0.05);
  }, picture);
}
