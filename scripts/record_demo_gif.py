"""
使用 Python Playwright 自動操作本機 Docker 展示環境並產出無聲操作展示動圖（docs/assets/demo.gif）。

執行方式（於 Windows 本機 PowerShell，確認 Docker 容器已啟動）：
    python scripts/record_demo_gif.py
"""

from io import BytesIO
from pathlib import Path
from PIL import Image
from playwright.sync_api import sync_playwright

BASE_URL = "http://localhost"
OUTPUT_PATH = Path(__file__).resolve().parent.parent / "docs" / "assets" / "demo.gif"
VIEWPORT = {"width": 1280, "height": 760}
TARGET_SIZE = (1024, 608)


def capture_frame(page, frames: list[Image.Image], durations: list[int], duration_ms: int = 2200) -> None:
    """擷取目前可視視窗並轉為最佳化 GIF 影格。"""
    raw = page.screenshot(type="png", full_page=False)
    img = Image.open(BytesIO(raw)).convert("RGB")
    img = img.resize(TARGET_SIZE, Image.Resampling.LANCZOS)
    img = img.convert("P", palette=Image.Palette.ADAPTIVE, colors=256)
    frames.append(img)
    durations.append(duration_ms)


def main() -> None:
    frames: list[Image.Image] = []
    durations: list[int] = []

    with sync_playwright() as p:
        browser = p.chromium.launch(headless=True)
        context = browser.new_context(viewport=VIEWPORT, locale="zh-TW")
        page = context.new_page()

        # 1. 首頁：採購簽核列表（預設業務部主管視角）
        page.goto(f"{BASE_URL}/", wait_until="networkidle")
        page.wait_for_timeout(400)
        capture_frame(page, frames, durations, 2400)

        # 2. 展開底部 10 萬筆 EXPLAIN 實測對比面板
        explain_btn = page.get_by_role("button", name="展開 10 萬筆 EXPLAIN 對比 ▼")
        explain_btn.scroll_into_view_if_needed()
        explain_btn.click()
        page.wait_for_timeout(350)
        page.evaluate("window.scrollTo(0, document.body.scrollHeight)")
        page.wait_for_timeout(300)
        capture_frame(page, frames, durations, 2600)

        # 3. 單據詳情頁（#1 四階段簽核進度軸與不可竄改稽核紀錄）
        page.goto(f"{BASE_URL}/orders/1", wait_until="networkidle")
        page.wait_for_timeout(400)
        capture_frame(page, frames, durations, 2400)

        # 4. 頁頂切換為財務主管（王美玲）：展示財務視角與全站隱藏建單入口
        page.locator("form button.role-btn", has_text="財務主管").click()
        page.wait_for_load_state("networkidle")
        page.wait_for_timeout(400)
        capture_frame(page, frames, durations, 2200)

        # 5. 切換為一般員工（陳小明）並進入新增採購單頁，點選「一鍵帶入測試品項」
        page.locator("form button.role-btn", has_text="一般員工").click()
        page.wait_for_load_state("networkidle")
        page.goto(f"{BASE_URL}/orders/create", wait_until="networkidle")
        page.wait_for_timeout(300)
        page.get_by_role("button", name="帶入範例品項（NT$ 68,000）").click()
        page.wait_for_timeout(400)
        capture_frame(page, frames, durations, 2400)

        # 6. 系統防護與異常演練中心：實打後端驗證改價攔截與連點 409
        page.goto(f"{BASE_URL}/security-lab", wait_until="networkidle")
        page.wait_for_timeout(300)
        buttons = page.locator(".lab-card button[type='button']")
        if buttons.count() >= 2:
            buttons.nth(0).click()
            page.wait_for_timeout(800)
            buttons.nth(1).click()
            page.wait_for_timeout(800)
        capture_frame(page, frames, durations, 2600)

        # 7. 系統架構與 12 項品質檢查清單頁
        page.goto(f"{BASE_URL}/architecture", wait_until="networkidle")
        page.wait_for_timeout(400)
        capture_frame(page, frames, durations, 2400)

        browser.close()

    OUTPUT_PATH.parent.mkdir(parents=True, exist_ok=True)
    frames[0].save(
        OUTPUT_PATH,
        save_all=True,
        append_images=frames[1:],
        duration=durations,
        loop=0,
        optimize=True,
    )

    size_kb = OUTPUT_PATH.stat().st_size / 1024
    print(f"已產出無聲操作展示動圖：{OUTPUT_PATH}")
    print(f"總影格數：{len(frames)} ｜ 檔案大小：{size_kb:.1f} KB")


if __name__ == "__main__":
    main()
