/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file public/assets/js/workflow/ammonly-dag-renderer.js
 * @description DOM node builder, SVG cubic Bezier edge renderer, pointer drag/pan controller,
 *              and WCAG 2.2 keyboard interaction layer for `AmmonlyDagCanvas`.
 */
(function initAmmonlyDagRenderer(root) {
    function clearDomNode(n) {
        if (!n) return;
        if (globalThis.AmmonlyDom?.clear) globalThis.AmmonlyDom.clear(n);
        else if (n.replaceChildren) n.replaceChildren();
        else n.textContent = "";
    }
    const SVG_NS = "http://www.w3.org/2000/svg";
    const NODE_WIDTH = 220;
    const HEADER_OFFSET_Y = 42;

    function createSvgEl(doc, tag) {
        return typeof doc.createElementNS === "function"
            ? doc.createElementNS(SVG_NS, tag)
            : doc.createElement(tag);
    }

    function buildPortsContainer(doc, className, portClassPrefix, portMap, nodeId) {
        const wrap = doc.createElement("div");
        wrap.className = className;
        Object.keys(portMap).forEach((portKey) => {
            const port = doc.createElement("div");
            port.className = `${portClassPrefix} ${portKey}`;
            port.setAttribute("data-node-id", nodeId);
            port.setAttribute("data-port", portKey);
            wrap.appendChild(port);
        });
        return wrap;
    }

    const ALLOWED_CATEGORIES = new Set(["trigger", "condition", "action", "abort"]);
    const CATEGORY_ICONS = {
        trigger: "bi bi-lightning-charge-fill",
        condition: "bi bi-question-diamond-fill",
        action: "bi bi-gear-wide-connected",
        abort: "bi bi-x-octagon-fill",
        default: "bi bi-puzzle",
    };

    function buildSafeNodeCard(doc, node) {
        const rawCategory = String(node.data?.category || node.class || "").trim().toLowerCase();
        const category = ALLOWED_CATEGORIES.has(rawCategory) ? rawCategory : "default";
        const title = String(node.data?.title || node.name || "");
        const subtitle = String(node.data?.subtitle || node.data?.description || node.name || "");
        const safeNameId = String(node.name || "node").replaceAll(/[^a-zA-Z0-9_-]/g, "_");

        const card = doc.createElement("div");
        card.className = "workflow-node-card";

        const header = doc.createElement("div");
        header.className = `workflow-node-header workflow-node-header--${category}`;
        const icon = doc.createElement("i");
        icon.className = CATEGORY_ICONS[category] || CATEGORY_ICONS.default;
        icon.setAttribute("aria-hidden", "true");
        const headerSpan = doc.createElement("span");
        headerSpan.textContent = title;
        header.appendChild(icon);
        header.appendChild(headerSpan);

        const body = doc.createElement("div");
        body.className = "workflow-node-body";
        const titleEl = doc.createElement("div");
        titleEl.className = "workflow-node-title";
        titleEl.textContent = title;
        const subtitleEl = doc.createElement("div");
        subtitleEl.className = "workflow-node-subtitle";
        subtitleEl.id = `node-subtitle-${safeNameId}`;
        subtitleEl.textContent = subtitle;
        body.appendChild(titleEl);
        body.appendChild(subtitleEl);

        card.appendChild(header);
        card.appendChild(body);
        return card;
    }

    function mountNodeDom(canvas, id, node) {
        if (!canvas.stageEl) {
            return;
        }
        const doc = canvas._doc();
        const el = doc.createElement("div");
        const safeClass = String(node.class || "").replaceAll(/[^a-zA-Z0-9_\s-]/g, "").trim();
        el.id = `node-${id}`;
        el.className = `drawflow-node ${safeClass}`.trim();
        el.setAttribute("tabindex", "0");
        el.setAttribute("role", "group");
        el.setAttribute("data-node-id", id);
        el.setAttribute("aria-label", String(node.data?.title || node.name || ""));
        el.style.left = `${node.pos_x}px`;
        el.style.top = `${node.pos_y}px`;

        const contentWrap = doc.createElement("div");
        contentWrap.className = "drawflow_content_node";
        contentWrap.appendChild(buildSafeNodeCard(doc, node));

        el.appendChild(buildPortsContainer(doc, "inputs", "input", node.inputs, id));
        el.appendChild(contentWrap);
        el.appendChild(buildPortsContainer(doc, "outputs", "output", node.outputs, id));
        bindNodeEvents(canvas, id, el);
        canvas.stageEl.appendChild(el);
        canvas.nodeElements.set(id, el);
    }

    function bindNodeEvents(canvas, id, el) {
        el.addEventListener("mousedown", (evt) => {
            const portEl = evt.target?.closest?.(".output");
            if (portEl) {
                evt.stopPropagation();
                canvas.dragState = {
                    mode: "connect",
                    fromNode: id,
                    fromPort: portEl.getAttribute("data-port") || "output_1",
                };
                return;
            }
            evt.stopPropagation();
            canvas.selectNode(id);
            const node = canvas.nodes.get(id);
            canvas.dragState = {
                mode: "move",
                nodeId: id,
                startX: evt.clientX || 0,
                startY: evt.clientY || 0,
                origX: node ? node.pos_x : 0,
                origY: node ? node.pos_y : 0,
            };
        });

        el.addEventListener("keydown", (evt) => handleNodeKeydown(canvas, id, el, evt));
    }

    const ARROW_VECTORS = {
        ArrowLeft: [-1, 0],
        ArrowRight: [1, 0],
        ArrowUp: [0, -1],
        ArrowDown: [0, 1],
    };

    function moveNodeByArrowKey(canvas, node, el, key, shiftKey) {
        const vec = ARROW_VECTORS[key];
        const step = shiftKey ? 32 : 16;
        node.pos_x += vec[0] * step;
        node.pos_y += vec[1] * step;
        el.style.left = `${node.pos_x}px`;
        el.style.top = `${node.pos_y}px`;
        renderConnections(canvas);
    }

    function handleNodeKeydown(canvas, id, el, evt) {
        const node = canvas.nodes.get(id);
        if (!node) {
            return;
        }
        if (evt.key === "Enter" || evt.key === " ") {
            evt.preventDefault();
            canvas.selectNode(id);
        } else if (evt.key === "Escape") {
            canvas.selectNode(null);
        } else if ((evt.key === "Delete" || evt.key === "Backspace") && !node.name.startsWith("trigger_")) {
            evt.preventDefault();
            canvas.removeNodeId(id);
        } else if (ARROW_VECTORS[evt.key]) {
            evt.preventDefault();
            moveNodeByArrowKey(canvas, node, el, evt.key, evt.shiftKey);
        }
    }

    function bindStageInteractions(canvas) {
        const doc = canvas._doc();
        canvas.container.addEventListener("mousedown", (evt) => {
            if (evt.target === canvas.container || evt.target === canvas.stageEl || evt.target === canvas.svgEl) {
                canvas.selectNode(null);
                canvas.dragState = {
                    mode: "pan",
                    startX: evt.clientX || 0,
                    startY: evt.clientY || 0,
                    origX: canvas.canvasX,
                    origY: canvas.canvasY,
                };
            }
        });

        doc.addEventListener("mousemove", (evt) => {
            if (!canvas.dragState) {
                return;
            }
            const st = canvas.dragState;
            if (st.mode === "move") {
                const node = canvas.nodes.get(st.nodeId);
                const el = canvas.nodeElements.get(st.nodeId);
                if (node && el) {
                    node.pos_x = Math.round(st.origX + (evt.clientX - st.startX) / canvas.zoom);
                    node.pos_y = Math.round(st.origY + (evt.clientY - st.startY) / canvas.zoom);
                    el.style.left = `${node.pos_x}px`;
                    el.style.top = `${node.pos_y}px`;
                    renderConnections(canvas);
                }
            } else if (st.mode === "pan") {
                canvas.canvasX = st.origX + (evt.clientX - st.startX);
                canvas.canvasY = st.origY + (evt.clientY - st.startY);
                canvas._applyTransform();
            }
        });

        doc.addEventListener("mouseup", (evt) => {
            if (canvas.dragState?.mode === "connect") {
                const inPortEl = evt.target?.closest?.(".input");
                if (inPortEl) {
                    canvas.addConnection(
                        canvas.dragState.fromNode,
                        inPortEl.getAttribute("data-node-id"),
                        canvas.dragState.fromPort,
                        inPortEl.getAttribute("data-port") || "input_1"
                    );
                }
            }
            canvas.dragState = null;
        });
    }

    function renderConnections(canvas) {
        if (!canvas.svgEl) {
            return;
        }
        const doc = canvas._doc();
        clearDomNode(canvas.svgEl);
        canvas.nodes.forEach((srcNode, srcId) => {
            Object.keys(srcNode.outputs).forEach((outClass, outIdx) => {
                const conns = srcNode.outputs[outClass]?.connections || [];
                conns.forEach((conn) => {
                    const dstId = String(conn.node);
                    const dstNode = canvas.nodes.get(dstId);
                    if (!dstNode) {
                        return;
                    }
                    const inClass = conn.output || "input_1";
                    const inIdx = Math.max(0, Object.keys(dstNode.inputs).indexOf(inClass));
                    const x1 = srcNode.pos_x + NODE_WIDTH;
                    const y1 = srcNode.pos_y + HEADER_OFFSET_Y + outIdx * 24;
                    const x2 = dstNode.pos_x;
                    const y2 = dstNode.pos_y + HEADER_OFFSET_Y + inIdx * 24;
                    const dx = Math.max(60, Math.abs(x2 - x1) * canvas.curvature);

                    const group = createSvgEl(doc, "g");
                    group.setAttribute("class", `connection node_in_node-${dstId} node_out_node-${srcId}`);
                    const path = createSvgEl(doc, "path");
                    path.setAttribute("class", "main-path");
                    path.setAttribute("d", `M ${x1} ${y1} C ${x1 + dx} ${y1}, ${x2 - dx} ${y2}, ${x2} ${y2}`);
                    path.addEventListener("dblclick", () => {
                        canvas.removeSingleConnection(srcId, dstId, outClass, inClass);
                    });
                    group.appendChild(path);
                    canvas.svgEl.appendChild(group);
                });
            });
        });
    }

    root.AmmonlyDagRenderer = { createSvgEl, mountNodeDom, bindStageInteractions, renderConnections };
})(globalThis);
