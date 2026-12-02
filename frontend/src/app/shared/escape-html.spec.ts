import { escapeHtml } from './escape-html';

describe('escapeHtml', () => {
  it('escapes every character that would open markup or an attribute', () => {
    expect(escapeHtml('<img src="x" onerror=alert(1)> & co')).toBe(
      '&lt;img src=&quot;x&quot; onerror=alert(1)&gt; &amp; co',
    );
  });

  it('renders as the very text it was given', () => {
    const host = document.createElement('div');
    host.innerHTML = escapeHtml('a < b && "c" > d');
    expect(host.textContent).toBe('a < b && "c" > d');
    expect(host.children).toHaveLength(0);
  });
});
