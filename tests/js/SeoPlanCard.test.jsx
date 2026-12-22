/**
 * Unit tests for SeoPlanCard, the approval card for SEO details the assistant proposes.
 *
 * @see src/admin/components/Chat/SeoPlanCard.jsx
 */
import React from "react";
import { act } from "react";
import { createRoot } from "react-dom/client";
import apiFetch from "@wordpress/api-fetch";
import SeoPlanCard from "../../src/admin/components/Chat/SeoPlanCard";

jest.mock("@wordpress/api-fetch");
jest.mock("lucide-react", () => new Proxy({}, { get: () => () => <span /> }));

const plan = {
  id: "abc12345",
  plan_type: "seo",
  post_id: 7,
  post_type: "post",
  post_title: "Widgets",
  meta_title: "Widgets guide",
  og_description: "All about widgets.",
  excerpt: "A short look at widgets.",
  alt_text: "A blue widget",
  can_always_allow: false,
};

describe("SeoPlanCard", () => {
  let container;
  let root;

  beforeEach(() => {
    apiFetch.mockReset();
    container = document.createElement("div");
    document.body.appendChild(container);
    root = createRoot(container);
  });

  afterEach(() => {
    act(() => {
      root.unmount();
    });
    document.body.removeChild(container);
  });

  function render(planProps = plan, onDismiss = () => {}) {
    act(() => {
      root.render(<SeoPlanCard plan={planProps} onDismiss={onDismiss} />);
    });
  }

  function button(pattern) {
    return Array.from(container.querySelectorAll("button")).find(
      (b) =>
        pattern.test(b.textContent) ||
        pattern.test(b.getAttribute("aria-label") ?? ""),
    );
  }

  function click(element) {
    return act(async () => {
      element.dispatchEvent(new window.MouseEvent("click", { bubbles: true }));
    });
  }

  it("shows the four proposed fields, filled in", () => {
    render();

    const values = Array.from(container.querySelectorAll("textarea")).map(
      (field) => field.value,
    );
    expect(values).toEqual([
      "Widgets guide",
      "All about widgets.",
      "A short look at widgets.",
      "A blue widget",
    ]);
    expect(container.textContent).toContain("Widgets");
  });

  it("offers Always allow only to someone who may change the site list", () => {
    render();
    expect(button(/always allow/i)).toBeUndefined();

    act(() => {
      root.render(
        <SeoPlanCard
          plan={{ ...plan, can_always_allow: true }}
          onDismiss={() => {}}
        />,
      );
    });
    expect(button(/always allow/i)).toBeDefined();
  });

  it("sends the fields as they were edited when applied", async () => {
    apiFetch.mockResolvedValue({
      post_id: 7,
      edit_url: "http://example.com/wp-admin/post.php?post=7",
      updated: ["excerpt"],
      skipped: {},
    });
    render();

    const excerpt = container.querySelectorAll("textarea")[2];
    const setValue = Object.getOwnPropertyDescriptor(
      window.HTMLTextAreaElement.prototype,
      "value",
    ).set;
    act(() => {
      setValue.call(excerpt, "My own excerpt");
      excerpt.dispatchEvent(new window.Event("input", { bubbles: true }));
    });
    await click(button(/apply seo details/i));

    expect(apiFetch).toHaveBeenCalledWith(
      expect.objectContaining({
        path: "/plume/v1/plans/abc12345/execute",
        method: "POST",
        data: expect.objectContaining({
          excerpt: "My own excerpt",
          meta_title: "Widgets guide",
        }),
      }),
    );
    expect(container.textContent).toContain("SEO fields saved");
  });

  it("says which field was not saved, and why", async () => {
    apiFetch.mockResolvedValue({
      post_id: 7,
      edit_url: "",
      updated: [],
      skipped: { alt_text: "cannot_edit_image" },
    });
    render();

    await click(button(/apply seo details/i));

    expect(container.textContent).toContain(
      "Image alt text was not saved: you are not allowed to edit the image.",
    );
  });

  it("shows only the reasons when no field was saved", async () => {
    apiFetch.mockResolvedValue({
      post_id: 7,
      edit_url: "http://example.com/wp-admin/post.php?post=7",
      updated: [],
      skipped: {
        meta_title: "cannot_edit_field",
        og_description: "cannot_edit_field",
      },
    });
    render();

    await click(button(/apply seo details/i));

    expect(container.textContent).toContain(
      "Meta title was not saved: you are not allowed to edit this field.",
    );
    expect(container.textContent).toContain(
      "Description was not saved: you are not allowed to edit this field.",
    );
    expect(container.textContent).not.toContain("SEO fields saved");
    expect(container.querySelector(".plume-next-steps--inline")).toBeNull();
  });

  it("says what was saved alongside what was refused", async () => {
    apiFetch.mockResolvedValue({
      post_id: 7,
      edit_url: "",
      updated: ["og_description"],
      skipped: { meta_title: "cannot_edit_field" },
    });
    render();

    await click(button(/apply seo details/i));

    expect(container.textContent).toContain("SEO fields saved");
    expect(container.textContent).toContain(
      "Meta title was not saved: you are not allowed to edit this field.",
    );
  });

  it("confirms Always allow only when the server changed the list", async () => {
    apiFetch.mockResolvedValue({
      post_id: 7,
      edit_url: "",
      updated: ["excerpt"],
      skipped: {},
      permissions: { seo_meta: "allow" },
    });
    render({ ...plan, can_always_allow: true });

    await click(button(/always allow/i));

    expect(apiFetch.mock.calls[0][0].data.always_allow).toBe(true);
    expect(container.textContent).toContain("without asking");
  });

  it("shows the error and keeps the card when applying fails", async () => {
    apiFetch.mockRejectedValue(new Error("This post has been deleted."));
    render();

    await click(button(/apply seo details/i));

    expect(container.textContent).toContain("This post has been deleted.");
    expect(button(/apply seo details/i)).toBeDefined();
  });

  it("calls onDismiss from the close button", async () => {
    const onDismiss = jest.fn();
    render(plan, onDismiss);

    await click(button(/dismiss plan/i));

    expect(onDismiss).toHaveBeenCalled();
  });
});
