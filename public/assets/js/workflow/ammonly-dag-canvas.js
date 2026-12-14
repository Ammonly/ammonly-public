/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file public/assets/js/workflow/ammonly-dag-canvas.js
 * @description Zero-dependency Workflow DAG Canvas state engine and `Drawflow` drop-in adapter.
 *              Preserves 100% JSON (`drawflow.Home.data`) and method-signature compatibility
 *              with `workflow_editor.js`, `workflow_nodes.js`, and PHP `WorkflowDagParser`.
 */
(function initAmmonlyDagCanvas(root) {
    function clearDomNode(n) {
        if (!n) return;
        if (globalThis.AmmonlyDom?.clear) globalThis.AmmonlyDom.clear(n);
        else if (n.replaceChildren) n.replaceChildren();
        else n.textContent = "";
    }
    function cloneJson(val) {
        return val === undefined ? {} : JSON.parse(JSON.stringify(val));
    }

    function normalizePorts(rawPorts, prefix) {
        const out = {};
        if (!rawPorts || typeof rawPorts !== "object") {
            return out;
        }
        Object.entries(rawPorts).forEach(([key, port]) => {
            const conns = Array.isArray(port?.connections) ? cloneJson(port.connections) : [];
            out[key || `${prefix}_1`] = { connections: conns };
        });
        return out;
    }

    function registerDagListener(listeners, eventName, callback) {
        if (typeof callback !== "function") {
            return;
        }
        if (!listeners.has(eventName)) {
            listeners.set(eventName, []);
        }
        listeners.get(eventName).push(callback);
    }

    function emitDagListeners(listeners, eventName, payload) {
        const list = listeners.get(eventName) || [];
        for (const fn of list) {
            fn(payload);
        }
    }

    function initializeDagStage(canvas) {
        if (!canvas.container) {
            return;
        }
        const doc = canvas._doc();
        clearDomNode(canvas.container);
        canvas.container.classList.add("parent-drawflow");

        const stage = doc.createElement("div");
        stage.className = "drawflow ammonly-dag-stage";
        stage.setAttribute("role", "application");
        stage.setAttribute("aria-label", "Workflow DAG Canvas");

        const svg = root.AmmonlyDagRenderer.createSvgEl(doc, "svg");
        svg.setAttribute("class", "ammonly-dag-svg");
        stage.appendChild(svg);

        canvas.container.appendChild(stage);
        canvas.stageEl = stage;
        canvas.svgEl = svg;
        root.AmmonlyDagRenderer.bindStageInteractions(canvas);
    }

    function buildIndexedPorts(count, prefix) {
        const ports = {};
        for (let i = 1; i <= Number(count || 0); i += 1) {
            ports[`${prefix}_${i}`] = { connections: [] };
        }
        return ports;
    }

    function createDagNode(canvas, opts) {
        const id = String(canvas.nextId++);
        const record = {
            id: Number(id),
            name: String(opts.name || "node"),
            data: cloneJson(opts.data),
            class: String(opts.className || ""),
            html: String(opts.html || ""),
            typenode: false,
            inputs: buildIndexedPorts(opts.numInputs, "input"),
            outputs: buildIndexedPorts(opts.numOutputs, "output"),
            pos_x: Number(opts.posX || 0),
            pos_y: Number(opts.posY || 0),
        };
        canvas.nodes.set(id, record);
        root.AmmonlyDagRenderer?.mountNodeDom(canvas, id, record);
        canvas.emit("nodeCreated", id);
        return id;
    }

    function stripConnectionsToNode(other, removedId) {
        Object.values(other.outputs).forEach((port) => {
            port.connections = port.connections.filter((c) => String(c.node) !== removedId);
        });
        Object.values(other.inputs).forEach((port) => {
            port.connections = port.connections.filter((c) => String(c.node) !== removedId);
        });
    }

    function deleteDagNodeById(canvas, rawId) {
        const id = String(rawId).replace(/^node-/, "");
        if (!canvas.nodes.has(id)) {
            return;
        }
        canvas.nodes.forEach((other, otherId) => {
            if (otherId !== id) {
                stripConnectionsToNode(other, id);
            }
        });
        canvas.nodes.delete(id);
        const el = canvas.nodeElements.get(id);
        if (typeof el?.remove === "function") {
            el.remove();
        }
        canvas.nodeElements.delete(id);
        if (canvas.selectedNodeId === id) {
            canvas.selectedNodeId = null;
            canvas.emit("nodeUnselected", true);
        }
        root.AmmonlyDagRenderer?.renderConnections(canvas);
        canvas.emit("nodeRemoved", id);
    }

    function connectDagPorts(canvas, idOutput, idInput, outputClass, inputClass) {
        const src = canvas.nodes.get(String(idOutput));
        const dst = canvas.nodes.get(String(idInput));
        if (!src || !dst || String(idOutput) === String(idInput)) {
            return false;
        }
        const outPort = src.outputs[outputClass];
        const inPort = dst.inputs[inputClass];
        if (!outPort || !inPort) {
            return false;
        }
        const exists = outPort.connections.some(
            (c) => String(c.node) === String(idInput) && c.output === inputClass
        );
        if (exists) {
            return false;
        }
        outPort.connections.push({ node: String(idInput), output: inputClass });
        inPort.connections.push({ node: String(idOutput), input: outputClass });
        root.AmmonlyDagRenderer?.renderConnections(canvas);
        canvas.emit("connectionCreated", {
            output_id: String(idOutput),
            input_id: String(idInput),
            output_class: outputClass,
            input_class: inputClass,
        });
        return true;
    }

    function disconnectDagPorts(canvas, idOutput, idInput, outputClass, inputClass) {
        const src = canvas.nodes.get(String(idOutput));
        const dst = canvas.nodes.get(String(idInput));
        if (!src || !dst) {
            return false;
        }
        if (src.outputs[outputClass]) {
            src.outputs[outputClass].connections = src.outputs[outputClass].connections.filter(
                (c) => !(String(c.node) === String(idInput) && c.output === inputClass)
            );
        }
        if (dst.inputs[inputClass]) {
            dst.inputs[inputClass].connections = dst.inputs[inputClass].connections.filter(
                (c) => !(String(c.node) === String(idOutput) && c.input === outputClass)
            );
        }
        root.AmmonlyDagRenderer?.renderConnections(canvas);
        return true;
    }

    function resetDagCanvas(canvas) {
        canvas.nodes.clear();
        canvas.nodeElements.forEach((el) => {
            if (typeof el.remove === "function") {
                el.remove();
            }
        });
        canvas.nodeElements.clear();
        canvas.nextId = 1;
        canvas.selectedNodeId = null;
        root.AmmonlyDagRenderer?.renderConnections(canvas);
    }

    function importSingleRawNode(canvas, rawKey, rawNode) {
        if (!rawNode || typeof rawNode !== "object") {
            return 0;
        }
        const id = String(rawNode.id ?? rawKey);
        const numId = Number.parseInt(id, 10);
        const rawClass = String(rawNode.class || "");
        const safeClass = rawClass.replaceAll(/[^a-zA-Z0-9_\s-]/g, "").trim();
        const normalized = {
            id: Number.isFinite(numId) ? numId : id,
            name: String(rawNode.name || "node"),
            data: cloneJson(rawNode.data || {}),
            class: safeClass,
            html: "",
            typenode: false,
            inputs: normalizePorts(rawNode.inputs, "input"),
            outputs: normalizePorts(rawNode.outputs, "output"),
            pos_x: Number(rawNode.pos_x || 0),
            pos_y: Number(rawNode.pos_y || 0),
        };
        canvas.nodes.set(id, normalized);
        root.AmmonlyDagRenderer?.mountNodeDom(canvas, id, normalized);
        return Number.isFinite(numId) ? numId : 0;
    }

    function importDagPayload(canvas, payload) {
        canvas.clear();
        const homeData = payload?.drawflow?.[canvas.module]?.data || payload?.drawflow?.Home?.data || {};
        let maxNumericId = 0;
        Object.entries(homeData).forEach(([rawKey, rawNode]) => {
            const numId = importSingleRawNode(canvas, rawKey, rawNode);
            if (numId > maxNumericId) {
                maxNumericId = numId;
            }
        });
        canvas.nextId = maxNumericId + 1;
        root.AmmonlyDagRenderer?.renderConnections(canvas);
    }

    function applyDagSelection(canvas, id) {
        const targetId = id !== null && id !== undefined ? String(id) : null;
        canvas.nodeElements.forEach((el, nodeId) => {
            el.classList.toggle("selected", nodeId === targetId);
        });
        if (targetId && canvas.nodes.has(targetId)) {
            canvas.selectedNodeId = targetId;
            canvas.emit("nodeSelected", targetId);
        } else if (canvas.selectedNodeId !== null) {
            canvas.selectedNodeId = null;
            canvas.emit("nodeUnselected", true);
        }
    }

    class AmmonlyDagCanvas {
        /**
         * @param {HTMLElement} container Root canvas host element.
         */
        constructor(container) {
            this.container = container;
            this.curvature = 0.5;
            this.reroute = true;
            this.reroute_fix_curvature = true;
            this.zoom = 1;
            this.zoomMax = 1.8;
            this.zoomMin = 0.45;
            this.zoomStep = 0.1;
            this.canvasX = 0;
            this.canvasY = 0;
            this.module = "Home";
            this.nextId = 1;
            this.selectedNodeId = null;
            this.listeners = new Map();
            this.nodes = new Map();
            this.nodeElements = new Map();
            this.stageEl = null;
            this.svgEl = null;
            this.dragState = null;
        }

        _doc() {
            return this.container?.ownerDocument || root.document;
        }

        on(eventName, callback) {
            registerDagListener(this.listeners, eventName, callback);
        }

        emit(eventName, payload) {
            emitDagListeners(this.listeners, eventName, payload);
        }

        start() {
            initializeDagStage(this);
        }

        addNode(name, numInputs, numOutputs, posX, posY, className, data = {}, html = "") {
            return createDagNode(this, { name, numInputs, numOutputs, posX, posY, className, data, html });
        }

        getNodeFromId(id) {
            return this.nodes.get(String(id)) ?? null;
        }

        updateNodeDataFromId(id, data) {
            const node = this.getNodeFromId(id);
            if (node) {
                node.data = cloneJson(data);
            }
        }

        removeNodeId(rawId) {
            deleteDagNodeById(this, rawId);
        }

        addConnection(idOutput, idInput, outputClass, inputClass) {
            return connectDagPorts(this, idOutput, idInput, outputClass, inputClass);
        }

        removeSingleConnection(idOutput, idInput, outputClass, inputClass) {
            return disconnectDagPorts(this, idOutput, idInput, outputClass, inputClass);
        }

        clear() {
            resetDagCanvas(this);
        }

        export() {
            const data = {};
            this.nodes.forEach((node, id) => {
                data[id] = cloneJson(node);
            });
            return { drawflow: { [this.module]: { data } } };
        }

        import(payload) {
            importDagPayload(this, payload);
        }

        zoom_in() {
            this.zoom = Math.min(this.zoomMax, Math.round((this.zoom + this.zoomStep) * 100) / 100);
            this._applyTransform();
        }

        zoom_out() {
            this.zoom = Math.max(this.zoomMin, Math.round((this.zoom - this.zoomStep) * 100) / 100);
            this._applyTransform();
        }

        zoom_reset() {
            this.zoom = 1;
            this.canvasX = 0;
            this.canvasY = 0;
            this._applyTransform();
        }

        selectNode(id) {
            applyDagSelection(this, id);
        }

        _applyTransform() {
            if (this.stageEl) {
                this.stageEl.style.transform = `translate(${this.canvasX}px, ${this.canvasY}px) scale(${this.zoom})`;
            }
        }
    }

    root.AmmonlyDagCanvas = AmmonlyDagCanvas;
    root.Drawflow = AmmonlyDagCanvas;
})(globalThis);
