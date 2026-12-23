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

type Colour = readonly [red: number, green: number, blue: number];

function luminance(colour: Colour): number {
  const [red, green, blue] = colour.map((channel) => {
    const share = channel / 255;
    return share <= 0.04045 ? share / 12.92 : ((share + 0.055) / 1.055) ** 2.4;
  });
  return 0.2126 * red + 0.7152 * green + 0.0722 * blue;
}

/** The colour each stack of CSS colours shows when painted bottom to top. */
function paint(page: Page, stacks: string[][]): Promise<Colour[]> {
  return page.evaluate((layered) => {
    const context = document.createElement('canvas').getContext('2d', {
      willReadFrequently: true,
    })!;
    return layered.map((layers) => {
      for (const layer of layers) {
        context.fillStyle = layer;
        context.fillRect(0, 0, 1, 1);
      }
      const [red, green, blue] = context.getImageData(0, 0, 1, 1).data;
      return [red, green, blue] as const;
    });
  }, stacks);
}

async function contrastOn(page: Page, layers: string[], text: string): Promise<number> {
  const [behind, front] = await paint(page, [layers, [...layers, text]]);
  const [darker, lighter] = [luminance(behind), luminance(front)].sort(
    (left, right) => left - right,
  );
  return (lighter + 0.05) / (darker + 0.05);
}

/** The contrast of the element's text on its own fill, painted over each of `grounds`. */
export async function contrastOver(element: Locator, grounds: string[]): Promise<number[]> {
  const { color, fill } = await element.evaluate((node) => {
    const { color, backgroundColor } = getComputedStyle(node);
    return { color, fill: backgroundColor };
  });
  return Promise.all(grounds.map((ground) => contrastOn(element.page(), [ground, fill], color)));
}

/** The element's text colour against the brightest pixel of `picture`. */
export async function contrastOverBrightest(element: Locator, picture: string): Promise<number> {
  const { color, pixels } = await element.evaluate(async (node, encoded) => {
    const image = new Image();
    image.src = `data:image/png;base64,${encoded}`;
    await image.decode();
    const canvas = document.createElement('canvas');
    canvas.width = image.width;
    canvas.height = image.height;
    const context = canvas.getContext('2d', { willReadFrequently: true })!;
    context.drawImage(image, 0, 0);
    const { data } = context.getImageData(0, 0, canvas.width, canvas.height);
    const distinct = new Map<number, [number, number, number]>();
    for (let offset = 0; offset < data.length; offset += 4) {
      const [red, green, blue] = data.subarray(offset, offset + 3);
      distinct.set((red << 16) | (green << 8) | blue, [red, green, blue]);
    }
    return { color: getComputedStyle(node).color, pixels: [...distinct.values()] };
  }, picture);
  const brightest = pixels.reduce((best, pixel) =>
    luminance(pixel) > luminance(best) ? pixel : best,
  );
  return contrastOn(element.page(), [`rgb(${brightest.join(' ')})`], color);
}
