# Logo 头像版

成品：`public/images/nanmonee-logo.png`，512 × 512 PNG，保留原有背景。以人物脸部和猫耳作为识别主体，可用于头像或导航品牌图。

原图 `阳光下的薄荷猫耳少女.png` 保持不变。此版本使用内置 image_gen 处理构图，再通过 macOS sips 导出为 512 × 512；属于生成式编辑结果。

登录页和登录后侧栏已使用这个 PNG，桌面显示为 40 × 40，手机为 32 × 32，使用圆角并保留旁边的 `nanmonee` 文字。浏览器标签图标使用同一图片。入口统一在 `resources/views/layouts/app.blade.php`，尺寸样式在 `resources/css/app.css`。

生成时使用的完整提示词：

```text
Use case: identity-preserve. Asset type: square website logo/avatar crop. Input image 1 is the exact edit target, not a loose style reference. The user requests cropping this existing illustration into a logo-friendly size. Create ONE 1:1 square, 1024x1024 head portrait crop suitable for displaying at 32–64px in a navigation bar. Change ONLY framing/cropping and output dimensions. Preserve the original mint-green cat girl's exact face, amber eyes, expression, head tilt, mint hair, original visible cat ears, line work, sunlight, colors, and existing background. Do not redraw or redesign the character, do not simplify into a new icon, do not remove or alter existing facial details or the object at her mouth. Frame closely around the head, with the face centered and clearly readable; keep recognizable cat-ear details and a little breathing room around the head when possible, while reducing excess shoulders, clothing and background. No added text, lettering, watermark, frame, circle mask, gradients, or decorations. Preserve the original illustrated pixels and style as closely as possible. Opaque background, PNG output.
```
